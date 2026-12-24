<?php

declare(strict_types=1);

namespace App\Application\AccountDeletion\Services;

use App\Application\AccountDeletion\DTOs\InactiveAccountsSweepDTO;

/** The daily run over the accounts nobody uses (core#1060), from the scheduler */
interface InactiveAccountsInterface
{
    /**
     * Deactivates, through AccountDeletionInterface, the accounts whose period of inactivity is over and
     * that were warned with the whole notice, and warns the next ones. Never members of the association,
     * accounts with any role but the base one nor bots. Does nothing while the period is switched off or
     * cannot be read, nor while no mail would leave. One that fails is left as it was for the next run and
     * never stops the others; the administration gets one notice for the whole run, never whose they are.
     */
    public function sweep(): InactiveAccountsSweepDTO;
}
