<?php

declare(strict_types=1);

namespace App\Application\PeriodActivities\Contracts;

use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;

/**
 * Tells which activities the association held through a module in a period (core#1021): its events,
 * games, campaign sessions, tournaments, for a yearly report or any other summary. Modules return
 * their implementations from ModuleServiceProvider::registerPeriodActivitySources(); consumers never
 * call a source, they ask PeriodActivitiesInterface, which checks every answer and fails closed.
 *
 * It is not the activity contract of core#774 (ActivitySourceInterface), which reports what each
 * account did: this one reports activities, with guests, place, price and access, asked by date.
 *
 * What a source reports:
 *
 * - Only activities any signed-in member can know exist: published ones, never a draft or something
 *   cancelled. Never a person's name.
 * - The same for everybody: it never reads the signed-in user, the session or the request, since it
 *   is asked from queued jobs.
 * - Volunteers include whoever organized or ran it even when their name is not public (a hidden
 *   director, a tournament's organizers). That is an exception to the rule above, accepted because
 *   only totals ever leave this contract: consumers never show nor store the ids.
 * - What it does not know, as unknown (null, ActivityAttendanceDTO::unknown()), never as 0.
 */
interface PeriodActivitySourceInterface
{
    /** `<module>.<thing>` (`core.` for the core), see PeriodActivitySourceType. Consumers store it: it never changes */
    public function type(): string;

    /** Translated plural name of what it reports: «Partidas» */
    public function label(): string;

    /**
     * Every activity that STARTS in the period, each once, in one list; whether it is over by now
     * does not matter. One that started before the period and goes on into it belongs to the
     * earlier one. Read people in batches: a period may hold hundreds of activities.
     *
     * @return list<PeriodActivityDTO>
     */
    public function activities(ActivityPeriod $period): array;
}
