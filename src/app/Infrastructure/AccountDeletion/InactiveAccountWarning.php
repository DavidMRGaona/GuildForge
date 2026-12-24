<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

/** What came of going to warn an account nobody uses (core#1060) */
enum InactiveAccountWarning
{
    case Sent;

    /** Kept, used or warned since it was looked for */
    case NotNeeded;

    /** Its period is over, but whether it is of a member of the association is not known */
    case MembershipUnknown;
}
