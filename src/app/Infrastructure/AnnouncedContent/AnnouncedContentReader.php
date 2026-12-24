<?php

declare(strict_types=1);

namespace App\Infrastructure\AnnouncedContent;

use App\Application\AnnouncedContent\Contracts\AnnouncedContentSourceInterface;
use App\Application\AnnouncedContent\DTOs\AnnouncedContentSourceRegistrationDTO;
use App\Application\AnnouncedContent\Enums\AnnouncedContentStatus;
use App\Application\AnnouncedContent\Services\AnnouncedContentInterface;
use App\Application\AnnouncedContent\Services\AnnouncedContentSourceRegistryInterface;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Domain\AnnouncedContent\ValueObjects\AnnouncedContentType;
use App\Infrastructure\Support\DailyWarnings;
use App\Modules\ModuleLoader;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * Asks the source of a type whether something can still be announced (core#1169), failing closed.
 * Only the sources of the type's owner are built, once per call, so none keeps one job's state.
 *
 * Nobody answering is told apart from not being able to ask: `Missing` drops the announcement for
 * good, so it is only for a module that is disabled, incompatible (one whose module.json is missing
 * or unreadable included), uninstalled or does not offer the type, which is warned about while the
 * module runs. While something of its owner is broken (a source, its hook, or the whole module: enabled,
 * compatible and not loaded) the answer is `Failed`, since it may be the one that knows.
 */
final readonly class AnnouncedContentReader implements AnnouncedContentInterface
{
    public const string WARNING_PREFIX = 'announced_content:warned:';

    public function __construct(
        private AnnouncedContentSourceRegistryInterface $registry,
        private Container $container,
        private DailyWarnings $warnings,
        private InactiveModulesInterface $modules,
        private ModuleLoader $loader,
    ) {}

    public function statusOf(string $type, string $id, string $url): AnnouncedContentStatus
    {
        $parsed = AnnouncedContentType::tryFrom($type);

        // Nobody can offer such a type
        if (! $parsed instanceof AnnouncedContentType) {
            return AnnouncedContentStatus::Missing;
        }

        $broken = false;
        /** @var list<array{AnnouncedContentSourceRegistrationDTO, AnnouncedContentSourceInterface}> $found */
        $found = [];

        foreach ($this->registry->ofOwner($parsed->owner()) as $registration) {
            $built = $this->build($registration);

            if ($built === null) {
                $broken = true;
            } elseif ($built[0] === $parsed->value) {
                $found[] = [$registration, $built[1]];
            }
        }

        // Which of the two is right is not known
        if (count($found) > 1) {
            foreach ($found as [$registration]) {
                $this->warn($registration, 'duplicate_type');
            }

            return AnnouncedContentStatus::Failed;
        }

        if ($found === []) {
            if ($broken || $this->isOwnerBroken($parsed->owner())) {
                return AnnouncedContentStatus::Failed;
            }

            // It announced something and answers for nothing of the kind: every announcement of its is dropped
            if ($this->loader->isLoaded($parsed->owner())) {
                $this->warnAboutModule($parsed->owner(), 'type_not_offered');
            }

            return AnnouncedContentStatus::Missing;
        }

        [$registration, $source] = $found[0];

        try {
            return $source->isAnnounceable($id, $url) ? AnnouncedContentStatus::Announceable : AnnouncedContentStatus::Withdrawn;
        } catch (Throwable $exception) {
            $this->warn($registration, 'threw', $exception);

            return AnnouncedContentStatus::Failed;
        }
    }

    /**
     * The source and its type, or null (warned) when it cannot be asked: it does not build, is not a
     * source, or its type is invalid or somebody else's.
     *
     * @return array{string, AnnouncedContentSourceInterface}|null
     */
    private function build(AnnouncedContentSourceRegistrationDTO $registration): ?array
    {
        try {
            $source = $this->container->make($registration->class);

            if (! $source instanceof AnnouncedContentSourceInterface) {
                $this->warn($registration, 'not_a_source');

                return null;
            }

            $type = AnnouncedContentType::tryFrom($source->type());
        } catch (Throwable $exception) {
            $this->warn($registration, 'unbuildable', $exception);

            return null;
        }

        // A module named `core`, or a type named after somebody else, would answer for their content
        if ($type?->owner() !== $registration->owner() || $registration->module === AnnouncedContentType::CORE_OWNER) {
            $this->warn($registration, 'invalid_type');

            return null;
        }

        return [$type->value, $source];
    }

    /** Whether the owner should be answering and is not, or nobody can tell */
    private function isOwnerBroken(string $owner): bool
    {
        if ($this->registry->isUnreadable($owner)) {
            $this->warnAboutModule($owner, 'unreadable_hook');

            return true;
        }

        try {
            $broken = in_array($owner, $this->modules->read()->broken, true);
        } catch (Throwable $exception) {
            $this->warnAboutModule($owner, 'modules_unreadable', $exception);

            return true;
        }

        if ($broken) {
            $this->warnAboutModule($owner, 'module_not_loaded');
        }

        return $broken;
    }

    private function warnAboutModule(string $module, string $reason, ?Throwable $exception = null): void
    {
        $this->log($module.'|'.$reason, ['module' => $module, 'reason' => $reason], $exception);
    }

    private function warn(AnnouncedContentSourceRegistrationDTO $registration, string $reason, ?Throwable $exception = null): void
    {
        $this->log($registration->class.'|'.$reason, [
            'source' => $registration->class,
            'module' => $registration->owner(),
            'reason' => $reason,
        ], $exception);
    }

    /**
     * An exception goes by its class only: a message may carry what a person wrote.
     *
     * @param  array<string, string>  $context
     */
    private function log(string $id, array $context, ?Throwable $exception): void
    {
        if ($exception instanceof Throwable) {
            $context['exception'] = $exception::class;
        }

        $this->warnings->warn($id, 'Whether something can still be announced could not be asked', $context);
    }
}
