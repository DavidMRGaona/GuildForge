<?php

declare(strict_types=1);

namespace App\Application\AccountDeletion\Services;

use App\Application\AccountDeletion\DTOs\AccountDeletionSweepDTO;

/** The daily run over the accounts on their way out (core#1057), from the scheduler */
interface DueAccountDeletionsInterface
{
    /**
     * Anonymizes the accounts whose day has come, each one checked again under a lock. One that fails
     * stays as it was for the next run and never stops the others; the administration is told how
     * many failed and why, never whose.
     */
    public function complete(): AccountDeletionSweepDTO;

    /**
     * Reminds the administration, once per account, of the modules an erasure would not cover, whose data
     * would stay when accounts due soon are anonymized. Returns how many accounts it was about; none
     * when it could not be sent, which is tried again on the next run.
     */
    public function remindOfModulesLeftOut(): int;
}
