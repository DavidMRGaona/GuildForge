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
 * surrounding spaces), the first source to name one keeping it. Whoever is left out for not being
 * reachable any more still counts in `unidentified` and totalCount() (core#1173), bots never. It
 * fails closed: when any source cannot be built, throws or breaks the contract, or a module that
 * should be running is not and may have had people to name (core#1202), the result is Failed with
 * nobody, never a partial list. A module turned off on purpose is no failure.
 */
interface EventParticipantsInterface
{
    public function participantsOf(string $eventId): EventParticipantsResultDTO;
}
