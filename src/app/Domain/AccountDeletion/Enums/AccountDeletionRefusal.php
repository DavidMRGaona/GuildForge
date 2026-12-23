<?php

declare(strict_types=1);

namespace App\Domain\AccountDeletion\Enums;

/** Why an account cannot be put on its way out now (core#1057); nothing changes when refused */
enum AccountDeletionRefusal: string
{
    case Impersonating = 'impersonating';

    /** No such account, or already deactivated, anonymized or a bot */
    case UnknownAccount = 'unknown_account';

    /** Nobody else active holds the administrator role */
    case LastAdministrator = 'last_administrator';

    /** The grace period cannot be read, so no day can be promised */
    case GracePeriodUnavailable = 'grace_period_unavailable';

    /** A personal data source fails: what would be kept cannot be told, nor the erasure promised */
    case PersonalDataUnavailable = 'personal_data_unavailable';

    /** Asked for lack of use (core#1060), but it is in use, is kept or was not warned with the whole notice */
    case NotInactive = 'not_inactive';
}
