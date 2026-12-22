<?php

declare(strict_types=1);

namespace App\Domain\PeriodActivities;

/**
 * Who could take part in an activity (core#1021), from the widest to the narrowest. Existing values
 * never change, since consumers store them.
 */
enum PeriodActivityAccess: string
{
    /** Anybody, with or without an account on the site */
    case Open = 'open';
    /** Anybody with an account on the site, association member or not */
    case AccountOnly = 'account_only';
    /** Only members of the association */
    case MembersOnly = 'members_only';
    /** Only whoever was invited */
    case InviteOnly = 'invite_only';
}
