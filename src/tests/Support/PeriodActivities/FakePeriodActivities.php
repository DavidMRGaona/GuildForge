<?php

declare(strict_types=1);

namespace Tests\Support\PeriodActivities;

use App\Application\PeriodActivities\DTOs\PeriodActivitiesResultDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivitySourceResultDTO;
use App\Application\PeriodActivities\Services\PeriodActivitiesInterface;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;

/**
 * What a consumer of period activities reads in its tests (core#1021), without any source: bind it
 * as PeriodActivitiesInterface and say what each source answers. As the core's reader, it only
 * gives the activities that start in the period asked for.
 *
 *     $activities = new FakePeriodActivities;
 *     $activities->read('core.event', 'Eventos', [$event]);
 *     $activities->failed('game-tables.table', 'Partidas');
 *     $activities->unavailable('tournaments');
 *     $this->app->instance(PeriodActivitiesInterface::class, $activities);
 */
final class FakePeriodActivities implements PeriodActivitiesInterface
{
    /** @var list<ActivityPeriod> */
    public array $asked = [];

    /** @var array<string, array{label: string, activities: list<PeriodActivityDTO>|null}> Null when it failed */
    private array $sources = [];

    /** @var array<string, true> */
    private array $unavailable = [];

    private bool $modulesUnreadable = false;

    /** @var array<string, true> */
    private array $inactive = [];

    /** @var array<string, true> */
    private array $uninstalled = [];

    /**
     * @param  list<PeriodActivityDTO>  $activities
     */
    public function read(string $type, string $label, array $activities = []): self
    {
        $this->sources[$type] = ['label' => $label, 'activities' => $activities];

        return $this;
    }

    public function failed(string $type, string $label): self
    {
        $this->sources[$type] = ['label' => $label, 'activities' => null];

        return $this;
    }

    /** A module (`core` for the core) with a source that cannot even be asked, or enabled and not loaded */
    public function unavailable(string $module): self
    {
        $this->unavailable[$module] = true;

        return $this;
    }

    /** An installed module that is disabled or incompatible: its types are missing */
    public function inactive(string $module): self
    {
        $this->inactive[$module] = true;

        return $this;
    }

    /** A module uninstalled leaving its data, by the name people read: its types are missing */
    public function uninstalled(string $label): self
    {
        $this->uninstalled[$label] = true;

        return $this;
    }

    /** Which modules should be running cannot be read: no type is missing */
    public function modulesUnreadable(): self
    {
        $this->modulesUnreadable = true;

        return $this;
    }

    public function activities(ActivityPeriod $period): PeriodActivitiesResultDTO
    {
        $this->asked[] = $period;
        ksort($this->sources);
        ksort($this->unavailable);
        ksort($this->inactive);
        ksort($this->uninstalled);
        $results = [];

        foreach ($this->sources as $type => ['label' => $label, 'activities' => $activities]) {
            $results[] = $activities === null
                ? PeriodActivitySourceResultDTO::failed($type, $label)
                : PeriodActivitySourceResultDTO::read($type, $label, array_values(array_filter(
                    $activities,
                    static fn (PeriodActivityDTO $activity): bool => $period->contains($activity->startsAt),
                )));
        }

        return new PeriodActivitiesResultDTO($results, array_keys($this->unavailable), $this->modulesUnreadable, array_keys($this->inactive), array_keys($this->uninstalled));
    }
}
