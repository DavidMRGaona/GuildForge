<?php

declare(strict_types=1);

namespace App\Application\EventParticipants\Services;

use App\Application\EventParticipants\DTOs\ErasedEventGuestDTO;

/**
 * Keeps the people of an event from adding up when their data is erased (core#1281). A guest at
 * three tables is one person while the address is there; without it, each registration would count
 * as somebody else.
 *
 * A module asks it whenever it erases the address of guests who count in an event, in the same
 * transaction and once its rows no longer hold it, and marks the registrations it answers: those
 * people already count through another one, so they must not be in `unidentified` any more. The mark
 * says only that, never which other registration it was, so nothing links the rows of one person.
 */
interface ErasedEventGuestsInterface
{
    /**
     * The references of the ones that count already: somebody with that address still takes part in
     * the event, as a guest or with an account, through this module or another, or is in the list
     * before. The first one of a person nobody else counts is never in the answer.
     *
     * A figure never stops an erasure: when the participants of an event cannot be read, or the event
     * cannot be held, only the list is compared, and the total may go up as it did before.
     *
     * @param  list<ErasedEventGuestDTO>  $guests  only the ones that were in the source's `guests`
     * @return list<string>
     */
    public function countedAlready(array $guests): array;
}
