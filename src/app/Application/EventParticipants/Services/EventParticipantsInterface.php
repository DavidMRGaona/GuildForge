<?php

declare(strict_types=1);

namespace App\Application\EventParticipants\Services;

use App\Application\EventParticipants\DTOs\EventParticipantsResultDTO;

/**
 * Who took part in an event, joining every registered source: what consumers (the event's
 * surveys, for instance) ask, never a source directly.
 *
 * It never throws. Accounts come once each, in lower case, leaving out anonymized, deactivated,
 * unknown and bot accounts; guests come once per email address (compared without capitals or
 * surrounding spaces), the first source to name one keeping it. It fails closed: when any source
 * cannot be built, throws or breaks the contract, the result is Failed with nobody, never a
 * partial list.
 */
interface EventParticipantsInterface
{
    public function participantsOf(string $eventId): EventParticipantsResultDTO;
}
