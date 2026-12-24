<?php

declare(strict_types=1);

namespace App\Domain\AccountDeletion\Enums;

/** What came of restoring a deactivated account (core#1271); anything but Restored changed nothing */
enum AccountRestorationOutcome: string
{
    case Restored = 'restored';

    /** Somebody restored it before */
    case AlreadyActive = 'already_active';

    /** Its data was erased: it is nobody any more and never comes back */
    case Anonymized = 'anonymized';

    /** Deleted for good, or never there */
    case UnknownAccount = 'unknown_account';
}
