<?php

declare(strict_types=1);

namespace App\Application\AccountDeletion\Services;

use App\Application\AccountDeletion\DTOs\AccountRestorationDTO;
use App\Domain\AccountDeletion\Enums\AccountRestorationOutcome;

/**
 * How the administration brings a deactivated account back (core#1271), also one on its way out, whose
 * deletion is cancelled with it. Its owner has a way of their own (AccountDeletionInterface::cancel()).
 *
 * Who may do it is for the caller to check.
 */
interface AccountRestorationInterface
{
    /**
     * Decides with the account locked and read again, so that one anonymized meanwhile never comes back. All
     * or nothing: the account, its request to be deleted and the roles over their maximum of people.
     */
    public function restore(string $userId): AccountRestorationDTO;

    /**
     * Why it could not be restored now; null when it could. Locks nothing: for telling somebody, never for
     * deciding.
     */
    public function obstacle(string $userId): ?AccountRestorationOutcome;
}
