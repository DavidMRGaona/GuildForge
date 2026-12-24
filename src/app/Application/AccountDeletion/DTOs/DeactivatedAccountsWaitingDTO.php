<?php

declare(strict_types=1);

namespace App\Application\AccountDeletion\DTOs;

/** Deactivated accounts kept because no notice about them reaches the administration (core#1265) */
final readonly class DeactivatedAccountsWaitingDTO
{
    public function __construct(
        public int $accounts = 0,
        /** Nobody can be told now, and somebody would be were it not for having paused their mails */
        public bool $mailPaused = false,
    ) {}
}
