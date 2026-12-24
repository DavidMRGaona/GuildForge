<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Enums;

/**
 * The retention periods of the privacy policy (core#1056), set on the «Privacidad» page. The
 * defaults, bounds and which may be switched off are fixed here, so they are the same on every
 * site; each site only chooses a value inside them.
 */
enum RetentionPeriodKey: string
{
    /** Guests' personal data is anonymized this long after the activity ended or was cancelled */
    case GuestAnonymization = 'guest_anonymization';

    /** An account without activity for this long is warned and then deleted */
    case AccountInactivity = 'account_inactivity';

    /** How long before the deletion for inactivity the warning is sent */
    case InactivityNotice = 'inactivity_notice';

    /** How long a deleted account waits, deactivated, before it is anonymized */
    case DeletionGrace = 'deletion_grace';

    /** How long a former member's record is kept after leaving */
    case FormerMembers = 'former_members';

    /** How long the log of mails sent keeps each one (core#1140) */
    case EmailLog = 'email_log';

    /** How long a cookie choice is kept once it expired, not since it was made (core#1141) */
    case CookieConsentLog = 'cookie_consent_log';

    /**
     * How long the contact people of an archived organization are kept, since it was archived, since the last
     * note in its history or since the last of them was added, whichever is later (core#1194)
     */
    case ArchivedContacts = 'archived_contacts';

    /** How long it is kept that the administration answered somebody about their personal data (core#1059) */
    case DataRequests = 'data_requests';

    /**
     * How long the records of what the administration does keep each entry: the role history, the
     * impersonations (core#1266) and the ones modules keep of their own administration
     */
    case InternalLogs = 'internal_logs';

    public function unit(): RetentionUnit
    {
        return match ($this) {
            self::AccountInactivity, self::FormerMembers, self::CookieConsentLog, self::ArchivedContacts, self::DataRequests, self::InternalLogs => RetentionUnit::Years,
            default => RetentionUnit::Days,
        };
    }

    public function defaultAmount(): int
    {
        return match ($this) {
            self::GuestAnonymization => 90,
            self::AccountInactivity => 2,
            self::InactivityNotice => 30,
            self::DeletionGrace => 14,
            self::FormerMembers => 6,
            self::EmailLog => 90,
            self::CookieConsentLog => 3,
            self::ArchivedContacts => 2,
            // What the law gives to claim that a right was not attended (LOPDGDD, art. 72.1.k)
            self::DataRequests => 3,
            self::InternalLogs => 3,
        };
    }

    public function minimum(): int
    {
        return match ($this) {
            self::GuestAnonymization => 30,
            self::AccountInactivity, self::FormerMembers, self::CookieConsentLog, self::ArchivedContacts, self::DataRequests, self::InternalLogs => 1,
            self::InactivityNotice, self::DeletionGrace => 7,
            // The quota and the statistics count the current month
            self::EmailLog => 31,
        };
    }

    public function maximum(): int
    {
        return match ($this) {
            self::GuestAnonymization, self::EmailLog => 730,
            self::AccountInactivity => 10,
            self::InactivityNotice => 90,
            self::DeletionGrace => 30,
            self::FormerMembers => 15,
            self::CookieConsentLog, self::ArchivedContacts, self::DataRequests, self::InternalLogs => 6,
        };
    }

    /**
     * Only these may be switched off, at the risk of whoever does it: the data is then kept
     * without a limit. An association may want to keep the name of everybody who was in its members'
     * register (core#1236), or who was given each role and by whom (core#1266). The others protect the person (a notice, a grace period) or are logs nobody
     * needs for ever.
     */
    public function canBeDisabled(): bool
    {
        return match ($this) {
            self::GuestAnonymization, self::AccountInactivity, self::FormerMembers, self::InternalLogs => true,
            default => false,
        };
    }

    /**
     * Whether a shorter period erases, at the next run, data that is kept today, so whoever shortens it
     * must accept losing it. Not the notice, which only says when somebody is told, nor the grace period:
     * an account already leaving keeps the day it was given.
     */
    public function shorteningErases(): bool
    {
        return $this !== self::InactivityNotice && $this !== self::DeletionGrace;
    }

    public function allows(int $amount): bool
    {
        return $amount >= $this->minimum() && $amount <= $this->maximum();
    }
}
