<?php

declare(strict_types=1);

namespace App\Application\EventParticipants\DTOs;

use App\Application\EventParticipants\Enums\EventParticipantsOutcome;

/**
 * Who took part in an event, every source joined. Only a Read result is an answer: a Failed one
 * must never be taken as "nobody" (no survey is offered or sent on it, nothing is deleted).
 *
 * It answers two questions (core#1173). Who can be reached: `$userIds`, `$guests` and count(). How
 * many people there were: totalCount(), which adds the ones who cannot be reached any more, so the
 * figure of an event does not go down when somebody leaves the site.
 */
final readonly class EventParticipantsResultDTO
{
    /**
     * @param  list<string>  $userIds  accounts in lower case, each once
     * @param  list<EventGuestDTO>  $guests  each email address once, references prefixed with the source's module
     * @param  int  $unidentified  people who took part and are in neither list: accounts anonymized, deactivated or
     *                             gone, and guests whose data was erased. Never bots
     */
    private function __construct(
        public EventParticipantsOutcome $outcome,
        public array $userIds,
        public array $guests,
        public int $unidentified,
    ) {}

    /**
     * @param  list<string>  $userIds
     * @param  list<EventGuestDTO>  $guests
     */
    public static function read(array $userIds, array $guests, int $unidentified = 0): self
    {
        return new self(EventParticipantsOutcome::Read, $userIds, $guests, $unidentified);
    }

    public static function failed(): self
    {
        return new self(EventParticipantsOutcome::Failed, [], [], 0);
    }

    public function isRead(): bool
    {
        return $this->outcome === EventParticipantsOutcome::Read;
    }

    /**
     * How many people can be reached now: accounts plus guests. For telling, inviting or surveying
     * them, never for a figure of attendance: it goes down when somebody leaves the site.
     */
    public function count(): int
    {
        return count($this->userIds) + count($this->guests);
    }

    /**
     * How many people took part, whether they can still be told apart or not: the one for figures.
     */
    public function totalCount(): int
    {
        return $this->count() + $this->unidentified;
    }
}
