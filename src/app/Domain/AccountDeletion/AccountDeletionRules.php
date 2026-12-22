<?php

declare(strict_types=1);

namespace App\Domain\AccountDeletion;

final class AccountDeletionRules
{
    /** Days before an account's data goes when the administration is reminded of modules that would keep theirs */
    public const int MODULES_REMINDER_DAYS = 3;
}
