<?php

declare(strict_types=1);

namespace App\Domain\AccountDeletion\Enums;

/** Why an account is on its way out (core#1057); the value is stored and logged */
enum AccountDeletionReason: string
{
    /** The person asked for it from the account settings */
    case OwnRequest = 'self';

    /** Nobody used the account for too long (core#1060) */
    case Inactivity = 'inactive';
}
