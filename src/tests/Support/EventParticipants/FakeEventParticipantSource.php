<?php

declare(strict_types=1);

namespace Tests\Support\EventParticipants;

use App\Application\EventParticipants\Contracts\EventParticipantSourceInterface;
use App\Application\EventParticipants\DTOs\EventParticipantsDTO;

/**
 * A participant source for tests: answers what it was given for each event, and remembers
 * which events it was asked about. Module tests use it to stand for another module's source.
 */
class FakeEventParticipantSource implements EventParticipantSourceInterface
{
    /** @var list<string> */
    public array $asked = [];

    /**
     * @param  array<string, EventParticipantsDTO>  $byEvent
     */
    public function __construct(private array $byEvent = []) {}

    public function set(string $eventId, EventParticipantsDTO $participants): void
    {
        $this->byEvent[$eventId] = $participants;
    }

    public function participantsOf(string $eventId): EventParticipantsDTO
    {
        $this->asked[] = $eventId;

        return $this->byEvent[$eventId] ?? new EventParticipantsDTO;
    }
}
