<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Pieces;

use App\Application\Legal\Contracts\PrivacyPolicyPiecesInterface;
use App\Application\Legal\DTOs\PolicyCategoryDTO;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyPiecesDTO;
use App\Application\Legal\DTOs\PolicyPiecesSetDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Application\Legal\Services\PrivacyPolicyPiecesReaderInterface;
use App\Application\Legal\Services\PrivacyPolicyPiecesRegistryInterface;
use App\Application\Modules\DTOs\ModulesNotRunningDTO;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Domain\Legal\Exceptions\InvalidPolicyPieceException;
use App\Domain\SiteBlocks\ValueObjects\SiteBlockKey;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * Scoped. See PrivacyPolicyPiecesReaderInterface: a module with anything wrong says nothing and is listed
 * as unreadable. What is read is remembered per language, since the texts are translated when built.
 */
final class PrivacyPolicyPiecesReader implements PrivacyPolicyPiecesReaderInterface
{
    public const string WARNING_PREFIX = 'privacy_pieces:warned:';

    public const int MAX_USES = 12;

    public const int MAX_CATEGORIES = 8;

    public const int MAX_LINES = 12;

    public const int MAX_ITEMS_PER_SLOT = 10;

    private readonly DailyWarnings $warnings;

    /** @var array<string, PolicyPiecesSetDTO> */
    private array $read = [];

    public function __construct(
        private readonly PrivacyPolicyPiecesRegistryInterface $registry,
        private readonly Container $container,
        private readonly InactiveModulesInterface $inactiveModules,
        ?Cache $cache = null,
    ) {
        $this->warnings = new DailyWarnings(
            self::WARNING_PREFIX,
            fn (): Cache => $cache ?? $this->container->make(Cache::class),
        );
    }

    public function read(): PolicyPiecesSetDTO
    {
        $locale = (string) $this->container->make('translator')->getLocale();

        return $this->read[$locale] ??= $this->build();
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
                $modules[$module] = $this->readModule($module, $classes);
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
     * @param  list<class-string>  $classes
     */
    private function readModule(string $module, array $classes): PolicyPiecesDTO
    {
        $uses = $categories = $retention = $recipients = $transfers = $leaving = $items = [];
        $keys = [];
        $perSlot = [];

        foreach ($classes as $class) {
            try {
                $pieces = $this->container->make($class);

                if (! $pieces instanceof PrivacyPolicyPiecesInterface) {
                    throw new PiecesRefused($class, 'contract');
                }

                foreach ($this->listOf($pieces->uses(), PolicyUseDTO::class, $class) as $use) {
                    $key = SiteBlockKey::tryFrom($use->key);

                    if (! $key instanceof SiteBlockKey || $key->owner() !== $module) {
                        throw new PiecesRefused($class, 'owner');
                    }

                    if (isset($keys[$use->key])) {
                        throw new PiecesRefused($class, 'duplicate');
                    }

                    $keys[$use->key] = true;
                    $uses[] = $use;
                }

                array_push($categories, ...$this->listOf($pieces->categories(), PolicyCategoryDTO::class, $class));

                foreach ($this->listOf($pieces->retention(), PolicyLineDTO::class, $class) as $line) {
                    // «<strong>Contactos de otras organizaciones:</strong> …»: the core does not add the label
                    if (preg_match('/^<strong>[^<]+:<\/strong> /', $line->text) !== 1) {
                        throw new PiecesRefused($class, 'retention_label');
                    }

                    $retention[] = $line;
                }

                array_push($recipients, ...$this->listOf($pieces->recipients(), PolicyLineDTO::class, $class));
                array_push($transfers, ...$this->listOf($pieces->transfers(), PolicyLineDTO::class, $class));
                array_push($leaving, ...$this->listOf($pieces->leaving(), PolicyLineDTO::class, $class));

                foreach ($this->listOf($pieces->listItems(), PolicyListItemDTO::class, $class) as $item) {
                    $perSlot[$item->slot->value] = ($perSlot[$item->slot->value] ?? 0) + 1;

                    if ($perSlot[$item->slot->value] > self::MAX_ITEMS_PER_SLOT) {
                        throw new PiecesRefused($class, 'too_many');
                    }

                    $items[] = $item;
                }

                if (count($uses) > self::MAX_USES || count($categories) > self::MAX_CATEGORIES || max(count($retention), count($recipients), count($transfers), count($leaving)) > self::MAX_LINES) {
                    throw new PiecesRefused($class, 'too_many');
                }
            } catch (PiecesRefused $refused) {
                throw $refused;
            } catch (InvalidPolicyPieceException $exception) {
                // A piece the module could not even build: a text too long, markup, a key that is not a key
                throw new PiecesRefused($class, 'invalid', $exception::class, $exception->getMessage());
            } catch (Throwable $exception) {
                throw new PiecesRefused($class, 'build', $exception::class);
            }
        }

        usort($uses, static fn (PolicyUseDTO $a, PolicyUseDTO $b): int => [$a->order, $a->key] <=> [$b->order, $b->key]);
        usort($categories, static fn (PolicyCategoryDTO $a, PolicyCategoryDTO $b): int => [$a->order, $a->label] <=> [$b->order, $b->label]);

        foreach ([&$retention, &$recipients, &$transfers, &$leaving] as &$lines) {
            usort($lines, static fn (PolicyLineDTO $a, PolicyLineDTO $b): int => [$a->order, $a->text] <=> [$b->order, $b->text]);
        }

        unset($lines);
        usort($items, static fn (PolicyListItemDTO $a, PolicyListItemDTO $b): int => [$a->slot->value, $a->order, $a->text] <=> [$b->slot->value, $b->order, $b->text]);

        return new PolicyPiecesDTO($module, $uses, $categories, $retention, $recipients, $transfers, $leaving, $items);
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $type
     * @param  class-string  $class
     * @return list<T>
     */
    private function listOf(mixed $values, string $type, string $class): array
    {
        if (! is_array($values) || ! array_is_list($values)) {
            throw new PiecesRefused($class, 'shape');
        }

        foreach ($values as $value) {
            if (! $value instanceof $type) {
                throw new PiecesRefused($class, 'shape');
            }
        }

        return $values;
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
