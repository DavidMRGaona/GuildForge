<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Pieces;

use App\Application\Legal\DTOs\PolicyPiecesSetDTO;
use App\Application\Legal\Services\PrivacyPolicyPiecesReaderInterface;
use App\Application\Legal\Services\PrivacyPolicyPiecesRegistryInterface;
use App\Application\Modules\DTOs\ModulesNotRunningDTO;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Throwable;

/**
 * Scoped. See PrivacyPolicyPiecesReaderInterface: a module with anything wrong says nothing and is listed
 * as unreadable. It always reads in Spanish, whatever the language of the request or the job: the policy is written in Spanish only.
 */
final class PrivacyPolicyPiecesReader implements PrivacyPolicyPiecesReaderInterface
{
    public const string WARNING_PREFIX = 'privacy_pieces:warned:';

    /** The only language the policy is read and written in */
    public const string LANGUAGE = 'es';

    public const int MAX_ITEMS_PER_SLOT = PiecesBuilder::MAX_ITEMS_PER_SLOT;

    private readonly DailyWarnings $warnings;

    private readonly PiecesBuilder $builder;

    private ?PolicyPiecesSetDTO $read = null;

    public function __construct(
        private readonly PrivacyPolicyPiecesRegistryInterface $registry,
        private readonly Container $container,
        private readonly InactiveModulesInterface $inactiveModules,
        ?Cache $cache = null,
        ?PiecesBuilder $builder = null,
    ) {
        $this->builder = $builder ?? new PiecesBuilder($container);
        $this->warnings = new DailyWarnings(
            self::WARNING_PREFIX,
            fn (): Cache => $cache ?? $this->container->make(Cache::class),
        );
    }

    public function read(): PolicyPiecesSetDTO
    {
        if ($this->read instanceof PolicyPiecesSetDTO) {
            return $this->read;
        }

        // Whatever the language of the request or of the queued job: the policy is in Spanish (core#1285)
        $app = $this->container->make(Application::class);
        $previous = $app->getLocale();

        try {
            $app->setLocale(self::LANGUAGE);

            return $this->read = $this->build();
        } finally {
            $app->setLocale($previous);
        }
    }

    private function build(): PolicyPiecesSetDTO
    {
        /** @var array<string, list<class-string>> $byModule */
        $byModule = [];

        foreach ($this->registry->classes() as $class => $module) {
            $byModule[$module][] = $class;
        }

        /** @var array<string, array{class: string, reason: string, detail?: string}> $problems */
        $problems = [];

        foreach ($this->registry->markedUnreadable() as $module => $reason) {
            $problems[$module] = ['class' => '-', 'reason' => $reason];
            $this->warn($module, '-', $reason);
        }

        $modules = [];

        foreach ($byModule as $module => $classes) {
            if (isset($problems[$module])) {
                continue;
            }

            try {
                $modules[$module] = $this->builder->build($module, $classes);
            } catch (PiecesRefused $refused) {
                $problems[$module] = ['class' => $refused->class, 'reason' => $refused->reason] + ($refused->detail === null ? [] : ['detail' => $refused->detail]);
                $this->warn($module, $refused->class, $refused->reason, $refused->exception);
            }
        }

        ksort($modules);
        ksort($problems);
        $unreadable = array_keys($problems);

        $running = $this->modulesNotRunning();
        $broken = $running instanceof ModulesNotRunningDTO ? $running->broken : [];
        $inactive = $running instanceof ModulesNotRunningDTO ? $running->inactive : [];

        // A module that is unreadable or not running says nothing, so it is never taken for one that has no piece
        $undeclared = array_values(array_diff($this->registry->undeclared(), $unreadable, $broken, $inactive, array_keys($modules)));

        return new PolicyPiecesSetDTO(array_values($modules), $unreadable, $problems, $undeclared, $broken, $inactive, $running instanceof ModulesNotRunningDTO);
    }

    /**
     * Null when they cannot be read: an answer that cannot say what it left out never looks complete.
     */
    private function modulesNotRunning(): ?ModulesNotRunningDTO
    {
        try {
            $modules = $this->inactiveModules->read();
        } catch (Throwable $exception) {
            $this->warnings->warn('reader|modules', 'The installed modules could not be read, so the privacy policy pieces cannot be said to be complete.', ['reason' => 'modules', 'exception' => $exception::class]);

            return null;
        }

        if ($modules->broken !== []) {
            $this->warnings->warn('reader|broken|'.implode(',', $modules->broken), 'Enabled modules did not load, so their privacy policy pieces are missing.', ['reason' => 'not_loaded', 'modules' => $modules->broken]);
        }

        return $modules;
    }

    private function warn(string $module, string $class, string $reason, ?string $exception = null): void
    {
        // Never the message of an exception: a module's text may carry what a person can see
        $this->warnings->warn('pieces|'.$module.'|'.$class.'|'.$reason, 'The privacy policy pieces of a module cannot be used, so the module is left out and listed as unreadable.', array_filter([
            'module' => $module,
            'class' => $class,
            'reason' => $reason,
            'exception' => $exception,
        ], static fn (?string $value): bool => $value !== null && $value !== '-'));
    }
}
