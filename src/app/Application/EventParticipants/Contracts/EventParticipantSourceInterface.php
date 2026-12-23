<?php

declare(strict_types=1);

namespace App\Application\EventParticipants\Contracts;

use App\Application\EventParticipants\DTOs\EventParticipantsDTO;

/**
 * Tells who takes part in an event through a module: its registrations, the people who play or
 * run the event's game tables, and so on. Modules return their implementations from
 * ModuleServiceProvider::registerEventParticipantSources(); consumers never call a source, they
 * ask EventParticipantsInterface, which joins every source and fails closed.
 *
 * A source answers what is true now (a cancelled table or a withdrawn registration no longer
 * counts) and the same for everybody: it never reads the signed-in user, the session or the
 * request, since it is asked from queued jobs and scheduled commands too. An event the module
 * knows nothing about has nobody. It reports only people who took part, never the event's
 * organizers for being organizers.
 */
interface EventParticipantSourceInterface
{
    /**
     * Accounts by user id (UUID) and guests without an account whose email address was confirmed.
     * The event id comes in lower case. Accounts are named whatever their state (the reader sorts
     * them out), and the guests with a confirmed place but no address anybody may write to go as a
     * number (`unidentified`), so the event's figure of attendance is the same before and after
     * their data is erased.
     */
    public function participantsOf(string $eventId): EventParticipantsDTO;
}
