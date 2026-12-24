<?php

declare(strict_types=1);

namespace App\Application\AccountDeletion\Services;

use App\Application\AccountDeletion\DTOs\DeactivatedAccountsSweepDTO;
use App\Application\AccountDeletion\DTOs\DeactivatedAccountsWaitingDTO;
use DateTimeImmutable;

/**
 * The accounts the administration deactivated (core#1265): how long they are kept, and what happens then.
 * Never the ones on their way out (AccountDeletionInterface), which have a day of their own.
 */
interface DeactivatedAccountsInterface
{
    /**
     * The daily run: anonymizes the ones whose period is over and that the administration was told of with the
     * whole notice, and tells it of the next ones. Does nothing while the period is switched off or cannot be
     * read. One that fails waits for the next run and never stops the others. The administration gets one
     * notice for the whole run at most, never whose they are.
     */
    public function sweep(): DeactivatedAccountsSweepDTO;

    /**
     * Keeps a deactivated account: its period starts again now, and it stays deactivated. False, changing
     * nothing, while impersonating and when it is no account the administration deactivated (any more). Who may
     * do it is for the caller to check.
     */
    public function keep(string $userId): bool;

    /**
     * The earliest day each of them may be anonymized from, for the ones among these accounts that the
     * administration deactivated. Empty while the period is switched off or cannot be read.
     *
     * @param  list<string>  $userIds
     * @return array<string, DateTimeImmutable> by account id
     */
    public function keptUntilAmong(array $userIds): array;

    /**
     * How many are kept because the administration could not be told of them a day after it was time to: no mail
     * leaves, it bounced, it is paused, or nobody gets these notices. Zero while the period is switched off or cannot be read.
     */
    public function waitingForANotice(): DeactivatedAccountsWaitingDTO;

    /** The same day for an account deactivated, or kept, now */
    public function keptUntilFromNow(): ?DateTimeImmutable;
}
