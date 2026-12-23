<?php

declare(strict_types=1);

namespace App\Application\AccountDeletion\DTOs;

/** An account deletion just asked for (core#1057) */
final readonly class RequestedAccountDeletionDTO
{
    public function __construct(
        public AccountDeletionDTO $deletion,
        /**
         * The mail with the link to cancel it could not be sent, or the mail settings stop it, so whoever asked has to be told to
         * write to the administration. Always false when asked for inside a caller's transaction: the
         * mail waits for that commit.
         */
        public bool $mailFailed = false,
        /** Modules an erasure would not cover now */
        public ModulesLeftOutDTO $modulesLeftOut = new ModulesLeftOutDTO,
    ) {}
}
