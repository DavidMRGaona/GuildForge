<?php

declare(strict_types=1);

namespace App\Application\EventParticipants\DTOs;

use App\Application\EventParticipants\Enums\EventParticipantsOutcome;

/**
 * Who took part in an event, every source joined. Only a Read result is an answer: a Failed one
 * must never be taken as "nobody" (no survey is offered or sent on it, nothing is deleted).
 */
final readonly class EventParticipantsResultDTO
{
    /**
     * @param  list<string>  $userIds  accounts in lower case, each once
     * @param  list<EventGuestDTO>  $guests  each email address once, references prefixed with the source's module
     */
    private function __construct(
        public EventParticipantsOutcome $outcome,
        public array $userIds,
        public array $guests,
    ) {}

    /**
     * @param  list<string>  $userIds
     * @param  list<EventGuestDTO>  $guests
     */
    public static function read(array $userIds, array $guests): self
    {
        return new self(EventParticipantsOutcome::Read, $userIds, $guests);
    }

    public static function failed(): self
    {
        return new self(EventParticipantsOutcome::Failed, [], []);
    }

    public function isRead(): bool
    {
        return $this->outcome === EventParticipantsOutcome::Read;
    }

    /**
     * How many people took part: accounts plus guests.
     */
    public function count(): int
    {
        return count($this->userIds) + count($this->guests);
    }
}
