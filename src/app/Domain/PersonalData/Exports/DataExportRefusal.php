<?php

declare(strict_types=1);

namespace App\Domain\PersonalData\Exports;

enum DataExportRefusal: string
{
    /** A copy was asked for within the last day */
    case TooSoon = 'too_soon';

    /** The password it was asked for with is no longer the account's */
    case PasswordChanged = 'password_changed';

    /** An administrator is looking at the account: nothing of it is asked for or shown */
    case Impersonating = 'impersonating';

    /** No active account, or the request could not be kept */
    case Unavailable = 'unavailable';
}
