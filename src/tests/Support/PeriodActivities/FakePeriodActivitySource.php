<?php

declare(strict_types=1);

namespace Tests\Support\PeriodActivities;

use App\Application\PeriodActivities\Contracts\PeriodActivitySourceInterface;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use Throwable;

/**
 * A period activity source for tests (core#1021): answers the activities it holds that start in the
 * period, as a module's would from its tables, or throws the failure it was given, and remembers
 * the periods it was asked about. A test registers it by a container id bound to it.
 */
class FakePeriodActivitySource implements PeriodActivitySourceInterface
{
    /** @var list<ActivityPeriod> */
    public array $asked = [];

    /**
     * @param  list<PeriodActivityDTO>  $activities
     */
    public function __construct(
        private readonly string $type = 'example-module.thing',
        private array $activities = [],
        private readonly ?Throwable $failure = null,
        private readonly string $label = 'Cosas de ejemplo',
    ) {}

    public function add(PeriodActivityDTO $activity): void
    {
        $this->activities[] = $activity;
    }

    public function type(): string
    {
        return $this->type;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function activities(ActivityPeriod $period): array
    {
        $this->asked[] = $period;

        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        return array_values(array_filter(
            $this->activities,
            static fn (PeriodActivityDTO $activity): bool => $period->contains($activity->startsAt),
        ));
    }
}
