<?php

declare(strict_types=1);

namespace Tests\Support\PeriodTotals;

use App\Application\PeriodTotals\Contracts\PeriodTotalsSourceInterface;
use App\Application\PeriodTotals\DTOs\PeriodTotalDTO;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use Throwable;

/**
 * A period totals source for tests (core#1333): answers the totals it was given whatever the
 * period, or throws the failure it was given, and remembers the periods it was asked about. A test
 * registers it by a container id bound to it.
 */
class FakePeriodTotalsSource implements PeriodTotalsSourceInterface
{
    /** @var list<ActivityPeriod> */
    public array $asked = [];

    /**
     * @param  non-empty-list<PeriodTotalDTO>|null  $totals  one total of 0 things when null
     */
    public function __construct(
        private readonly string $type = 'example-module.thing',
        private readonly ?array $totals = null,
        private readonly ?Throwable $failure = null,
        private readonly string $label = 'Cosas de ejemplo',
    ) {}

    public function type(): string
    {
        return $this->type;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function totals(ActivityPeriod $period): array
    {
        $this->asked[] = $period;

        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        return $this->totals ?? [new PeriodTotalDTO('things', 'Cosas', 0)];
    }
}
