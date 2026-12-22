<?php

declare(strict_types=1);

namespace App\Application\SiteNotifications\Services;

use App\Domain\PersonalData\ValueObjects\PersonReference;
use InvalidArgumentException;

/**
 * The notices of the bell and the lines waiting for the daily digest that name somebody, whoever
 * they belong to (core#1152). A module calls it for its own records when it erases or deletes them;
 * the core does it for the account. An interface of its own, so test doubles of
 * SiteNotificationServiceInterface keep working.
 */
interface NoticesNamingPeopleInterface
{
    /**
     * Delete every notice and line that declared any of these people (`namedPeople`), and those an
     * account given here caused (`actorId`). A notice goes whole, a group too: its text cannot be
     * rewritten. In the caller's transaction, only in the database, idempotent.
     *
     * @param  list<PersonReference>  $people
     *
     * @throws InvalidArgumentException When any of them is not valid, before anything is deleted: an
     *                                  erasure must not look done while somebody is still named.
     */
    public function forget(array $people): void;
}
