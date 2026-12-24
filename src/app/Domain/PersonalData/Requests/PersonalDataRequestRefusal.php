<?php

declare(strict_types=1);

namespace App\Domain\PersonalData\Requests;

/**
 * Why nothing was looked up, handed over or erased (core#1059). Texts in personal_data.requests.refused.<value>.
 */
enum PersonalDataRequestRefusal: string
{
    case Impersonating = 'impersonating';

    case NotAllowed = 'not_allowed';

    case InvalidAddress = 'invalid_address';

    /** Several accounts proved the same address, written with other capitals */
    case AmbiguousAddress = 'ambiguous_address';

    case UnknownAccount = 'unknown_account';

    /** Its verified address cannot be read, so a copy would lack what is kept under it without saying so */
    case AddressUnreadable = 'address_unreadable';

    case OwnAccount = 'own_account';

    case LastAdministrator = 'last_administrator';

    /** Since the person was looked up, somebody proved the address, changed it or anonymized the account */
    case PersonChanged = 'person_changed';

    /** Only for a deactivated account, and somebody restored it meanwhile (core#1271) */
    case NotDeactivated = 'not_deactivated';

    /** What would be kept is not what whoever confirmed was shown */
    case KeptChanged = 'kept_changed';

    /** Whoever was to get the articles cannot */
    case TransferRefused = 'transfer_refused';

    /** A source failed, or could not be offered: `failedSources` names it */
    case PersonalDataUnavailable = 'personal_data_unavailable';

    case CopyTooLarge = 'copy_too_large';

    case CopyNotPrepared = 'copy_not_prepared';
}
