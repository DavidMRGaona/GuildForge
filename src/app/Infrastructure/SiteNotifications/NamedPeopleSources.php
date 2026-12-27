<?php

declare(strict_types=1);

namespace App\Infrastructure\SiteNotifications;

use App\Application\SiteNotifications\Contracts\NamedPeopleSourceInterface;
use App\Application\SiteNotifications\DTOs\NamedPeopleSourceRegistrationDTO;
use App\Application\SiteNotifications\Services\NamedPeopleSourceRegistryInterface;
use App\Domain\SiteBlocks\ValueObjects\SiteBlockKey;
use App\Infrastructure\PersonalData\NamedPeople;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * Builds the sources modules registered (core#1216). One that cannot be used is left out with a warning
 * a day, and its module counts as broken: nobody can tell which type it would answer for.
 */
final readonly class NamedPeopleSources
{
    private DailyWarnings $warnings;

    public function __construct(
        private NamedPeopleSourceRegistryInterface $registry,
        private Container $container,
    ) {
        $this->warnings = new DailyWarnings(NamedPeople::WARNING_PREFIX, static fn (): Cache => $container->make(Cache::class));
    }

    /**
     * @return array{array<string, NamedPeopleSourceInterface>, bool} by type, and whether something of the module is broken
     */
    public function ofOwner(string $module): array
    {
        $broken = $this->registry->isUnreadable($module);

        if ($broken) {
            $this->warn($module, 'unreadable_hook', ['module' => $module]);
        }

        $byType = [];

        foreach ($this->registry->ofOwner($module) as $registration) {
            $source = $this->build($registration);

            if (! $source instanceof NamedPeopleSourceInterface) {
                $broken = true;

                continue;
            }

            $byType[$source->type()][] = $source;
        }

        $sources = [];

        foreach ($byType as $type => $offered) {
            if (count($offered) > 1) {
                // Which of the two is right is not known
                $this->warn($type, 'duplicate_type', ['module' => $module, 'type' => $type]);
                $broken = true;

                continue;
            }

            $sources[$type] = $offered[0];
        }

        return [$sources, $broken];
    }

    /**
     * @return list<string>
     */
    public function owners(): array
    {
        return $this->registry->owners();
    }

    private function build(NamedPeopleSourceRegistrationDTO $registration): ?NamedPeopleSourceInterface
    {
        $context = ['source' => $registration->class, 'module' => $registration->module];

        try {
            $source = $this->container->make($registration->class);

            if (! $source instanceof NamedPeopleSourceInterface) {
                return $this->warn($registration->class, 'not_a_source', $context);
            }

            if (SiteBlockKey::tryFrom($source->type())?->owner() !== $registration->module) {
                return $this->warn($registration->class, 'invalid_type', $context);
            }

            return $source;
        } catch (Throwable $exception) {
            // The class alone: the message may carry somebody's data
            return $this->warn($registration->class, 'unbuildable', [...$context, 'exception' => $exception::class]);
        }
    }

    /**
     * @param  array<string, string>  $context
     */
    private function warn(string $about, string $reason, array $context): null
    {
        $this->warnings->warn('source|'.$about.'|'.$reason, 'A source of the people notices name cannot be used; nobody it answers for is checked.', [...$context, 'reason' => $reason]);

        return null;
    }
}
