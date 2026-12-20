<?php

declare(strict_types=1);

namespace App\Application\EventParticipants\DTOs;

use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Who takes part in an event through one source: accounts by user id, plus guests.
 */
final readonly class EventParticipantsDTO
{
    /** @var list<string> */
    public array $userIds;

    /** @var list<EventGuestDTO> */
    public array $guests;

    /**
     * An account listed twice (a player who also runs a table) counts once.
     *
     * @param  list<string>  $userIds
     * @param  list<EventGuestDTO>  $guests
     */
    public function __construct(array $userIds = [], array $guests = [])
    {
        foreach ($userIds as $userId) {
            if (! Str::isUuid($userId)) {
                throw new InvalidArgumentException('Event participants are accounts by their UUID.');
            }
        }

        $references = [];
        foreach ($guests as $guest) {
            if (isset($references[$guest->reference])) {
                throw new InvalidArgumentException("Event guest reference '{$guest->reference}' is used twice.");
            }

            $references[$guest->reference] = true;
        }

        $this->userIds = array_values(array_unique($userIds));
        $this->guests = $guests;
    }
}
