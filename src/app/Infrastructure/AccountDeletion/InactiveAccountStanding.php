<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

/** Whether an account nobody uses may leave because of whose it is (core#1060), whatever its dates */
enum InactiveAccountStanding
{
    /** Nothing about it stops it */
    case MayLeave;

    /** Never touched: a member of the association, any role but the base one, already deactivated */
    case Kept;

    /** Not touched either, but because nobody can tell whether it is of a member of the association */
    case MembershipUnknown;
}
