<?php

declare(strict_types=1);

namespace App\Application\PeriodActivities\DTOs;

use App\Domain\Activity\ActivityIdentifierRule;
use InvalidArgumentException;

/**
 * How many people an activity had in one part (attending it, or running it) and which of them have an
 * account (core#1021): accounts by id, guests without an account, and people nobody can identify any
 * more (an anonymized or deleted account).
 *
 * The ids are there only to tell members from the rest and to count different people while a figure
 * is worked out. They are NEVER shown and NEVER stored: only totals leave this contract, since it
 * reports people whose part is public nowhere (a director who hides their name, a tournament's
 * organizers). Unidentified people are «no data»: never count them as non-members.
 */
final readonly class ActivityPeopleDTO
{
    /** @var list<string> */
    public array $userIds;

    /**
     * An account listed twice counts once.
     *
     * @param  list<string>  $userIds  account UUIDs, kept in lower case
     * @param  int  $guests  people without an account
     * @param  int  $unidentified  people of whom only that they took part is known
     *
     * @throws InvalidArgumentException when an id is not an account id or a number is negative
     */
    public function __construct(
        array $userIds = [],
        public int $guests = 0,
        public int $unidentified = 0,
    ) {
        $accounts = [];
        foreach ($userIds as $userId) {
            // Never repeated in the message: it may be anything a person entered
            $accounts[] = ActivityIdentifierRule::userId($userId) ?? throw new InvalidArgumentException('The people of an activity are accounts by their UUID.');
        }

        if ($guests < 0 || $unidentified < 0) {
            throw new InvalidArgumentException('An activity cannot have fewer than no people.');
        }

        $this->userIds = array_values(array_unique($accounts));
    }

    public function count(): int
    {
        return count($this->userIds) + $this->guests + $this->unidentified;
    }
}
