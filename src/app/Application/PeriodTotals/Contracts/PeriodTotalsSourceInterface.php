<?php

declare(strict_types=1);

namespace App\Application\PeriodTotals\Contracts;

use App\Application\PeriodSources\Contracts\PeriodSourceInterface;
use App\Application\PeriodTotals\DTOs\PeriodTotalDTO;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;

/**
 * Tells how much there was of something in a period (core#1333): surveys answered, forum posts,
 * bookings of the venue, for a yearly report or any other summary. Modules return their
 * implementations from ModuleServiceProvider::registerPeriodTotalsSources(); consumers never call a
 * source, they ask PeriodTotalsInterface, which checks every answer and fails closed.
 *
 * It counts everything there was, also what no other contract may tell (anonymous answers,
 * restricted categories, erased accounts), because it says nothing about anybody. So:
 *
 * - Only figures: never an id, a name, a title nor a date, not even inside a key or a label.
 * - The same for everybody: it never reads the signed-in user, the session or the request, since it
 *   is asked from queued jobs.
 * - What cannot be worked out is an exception that goes up, and the whole source fails. Never a 0.
 */
interface PeriodTotalsSourceInterface extends PeriodSourceInterface
{
    /**
     * Always the same totals, in the order they are shown, whatever the period: one with nothing in
     * it gives zeros, never an empty list. Count in the database, with the bounds of the period.
     *
     * @return non-empty-list<PeriodTotalDTO>
     */
    public function totals(ActivityPeriod $period): array;
}
