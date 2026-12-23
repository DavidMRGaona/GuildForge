<?php

declare(strict_types=1);

namespace App\Application\EventParticipants\DTOs;

use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Who takes part in an event through one source: accounts by user id, plus guests. And how many
 * people more took part whom the source cannot hand over (core#1173): guests with a confirmed place
 * and no address anybody may write to, whether it was erased once their retention period was over,
 * was never confirmed or was never given. They only count, nobody can reach them.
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
     * @param  int  $unidentified  guests with a confirmed place who cannot be in `$guests`, from the start and not only once erased; never an account
     */
    public function __construct(array $userIds = [], array $guests = [], public int $unidentified = 0)
    {
        if ($unidentified < 0) {
            throw new InvalidArgumentException('The event participants nobody can identify cannot be a negative number.');
        }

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
