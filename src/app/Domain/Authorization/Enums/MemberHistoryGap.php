<?php

declare(strict_types=1);

namespace App\Domain\Authorization\Enums;

/**
 * Why the member history cannot tell something (core#1022), so whoever shows it can explain it.
 * None of these is a fault: a fault throws AssociationMemberHistoryUnavailableException.
 */
enum MemberHistoryGap: string
{
    /** No module keeps a members register and the site has no usable association member role */
    case NotConfigured = 'not_configured';

    /** A module keeps the members register but offers no history: the role never answers for it */
    case RegisterWithoutHistory = 'register_without_history';

    /** The day is older than what the register or the role history can tell */
    case BeforeHistory = 'before_history';

    /** The day has not come yet */
    case FutureDay = 'future_day';

    /** The association member role was given or taken by hand, leaving no trace of when */
    case UntraceableAccounts = 'untraceable_accounts';
}
