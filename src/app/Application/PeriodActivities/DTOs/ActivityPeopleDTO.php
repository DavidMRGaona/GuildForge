<?php

declare(strict_types=1);

namespace App\Application\PeriodActivities\DTOs;

use App\Domain\Activity\ActivityIdentifierRule;
use App\Domain\PeriodActivities\Exceptions\InvalidPeriodActivityException;
use App\Domain\PeriodActivities\PeriodActivityRule;
use JsonSerializable;
use LogicException;

/**
 * How many people an activity had in one part (attending it, or running it) and which of them have an
 * account (core#1021): accounts by id, guests without an account, and people nobody can identify any
 * more (an anonymized account, or a deleted one that is still counted).
 *
 * The ids are there only to tell members from the rest and to count different people while a figure
 * is worked out. They are NEVER shown and NEVER stored: only totals leave this contract, since it
 * reports people whose part is public nowhere (a director who hides their name, a tournament's
 * organizers). So dumping it hides them, and it refuses to be serialized or turned into JSON, also
 * inside an activity or a result: a queued job asks again instead of carrying what it read.
 *
 * Unidentified people are «no data»: never count them as non-members.
 */
final readonly class ActivityPeopleDTO implements JsonSerializable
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
     * @throws InvalidPeriodActivityException when an id is not an account id or a number is negative
     */
    public function __construct(
        #[\SensitiveParameter]
        array $userIds = [],
        public int $guests = 0,
        public int $unidentified = 0,
    ) {
        $accounts = [];
        foreach ($userIds as $userId) {
            $accounts[] = ActivityIdentifierRule::userId($userId) ?? throw InvalidPeriodActivityException::breaking(PeriodActivityRule::InvalidAccountId);
        }

        if ($guests < 0 || $unidentified < 0) {
            throw InvalidPeriodActivityException::breaking(PeriodActivityRule::NegativePeople);
        }

        $this->userIds = array_values(array_unique($accounts));
    }

    public function count(): int
    {
        return count($this->userIds) + $this->guests + $this->unidentified;
    }

    /**
     * @return never
     */
    public function __serialize(): array
    {
        throw new LogicException('The people of an activity are never stored: keep their totals.');
    }

    /**
     * @param  array<mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('The people of an activity are never stored: keep their totals.');
    }

    /**
     * @return never
     */
    public function jsonSerialize(): mixed
    {
        throw new LogicException('The people of an activity are never stored: keep their totals.');
    }

    /**
     * @return array<string, int|string>
     */
    public function __debugInfo(): array
    {
        return [
            'userIds' => sprintf('[%d hidden]', count($this->userIds)),
            'guests' => $this->guests,
            'unidentified' => $this->unidentified,
        ];
    }
}
