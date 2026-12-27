<?php

declare(strict_types=1);

namespace App\Application\PeriodTotals\Services;

use App\Application\PeriodTotals\DTOs\PeriodTotalsResultDTO;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;

/**
 * How much there was of everything the modules count in a period (core#1333): what consumers ask,
 * never a source directly. They need not know any module: the names to show come with the figures.
 *
 * It never throws and fails closed per source: a source that throws, breaks the contract, repeats a
 * key, gives no totals or shares its type with another is Failed whole, without touching the
 * others. One that cannot even be asked, or a module that is enabled but did not load, leaves its
 * module among the unavailable ones, never taken for one with nothing to count.
 */
interface PeriodTotalsInterface
{
    public function totals(ActivityPeriod $period): PeriodTotalsResultDTO;
}
