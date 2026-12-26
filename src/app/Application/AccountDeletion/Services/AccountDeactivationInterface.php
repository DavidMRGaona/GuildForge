<?php

declare(strict_types=1);

namespace App\Application\AccountDeletion\Services;

use App\Application\AccountDeletion\DTOs\AccountDeactivationDTO;
use App\Domain\Moderation\Exceptions\InvalidDecisionReasonException;

/**
 * Deactivates an account for the administration (core#1317). Whoever calls it has checked that the actor may.
 * Not for somebody leaving on their own or for lack of use: that is AccountDeletionInterface.
 */
interface AccountDeactivationInterface
{
    /**
     * @param  string|null  $reason  written for the owner, who is mailed with it; null deactivates without telling anybody
     *
     * @throws InvalidDecisionReasonException when it is blank or too long: nothing is deactivated then
     */
    public function deactivate(string $actorId, string $userId, ?string $reason): AccountDeactivationDTO;
}
