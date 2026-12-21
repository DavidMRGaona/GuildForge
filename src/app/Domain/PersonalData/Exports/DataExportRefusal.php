<?php

declare(strict_types=1);

namespace App\Domain\PersonalData\Exports;

enum DataExportRefusal: string
{
    /** A copy was asked for within the last day */
    case TooSoon = 'too_soon';

    /** An administrator is looking at the account: nothing of it is asked for or shown */
    case Impersonating = 'impersonating';

    /** No active account, or the request could not be kept */
    case Unavailable = 'unavailable';
}
