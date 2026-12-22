<?php

declare(strict_types=1);

namespace App\Application\PeriodActivities\Services;

use App\Application\PeriodActivities\DTOs\PeriodActivitiesResultDTO;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;

/**
 * The activities the association held in a period, from the core and every module that offers them
 * (core#1021): what consumers ask, never a source directly.
 *
 * It never throws and fails closed per source: a source that cannot be asked, throws, breaks the
 * contract, repeats an id, answers something outside the period, shares its type with another or
 * whose accounts cannot be checked is Failed, without touching the others. A module that is enabled
 * but did not load counts as failed too, never as one without activities. People are checked too:
 * an account that was anonymized, or deleted while its source still counts it, loses its id and
 * counts as unidentified, a bot is nobody, and a
 * deactivated account keeps its id.
 *
 * Only totals may be shown or stored from what it gives, NEVER account ids: volunteers include
 * people whose name is public nowhere. The attendance of an event is not here (the core's source
 * leaves it unknown): it is EventParticipantsInterface's answer.
 */
interface PeriodActivitiesInterface
{
    public function activities(ActivityPeriod $period): PeriodActivitiesResultDTO;
}
