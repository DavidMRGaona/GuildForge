<?php

declare(strict_types=1);

namespace App\Domain\Messaging;

/**
 * Fixed rules of private messaging (core#901). They are rules, not settings: a site only chooses
 * who may open conversations (MessagingOpenTo).
 */
final class MessagingRules
{
    /** Characters (code points) of one message at most; a context may lower it, never raise it */
    public const int MAX_BODY_LENGTH = 4000;

    /** Accounts in a free conversation, whoever opens it included */
    public const int MIN_PARTICIPANTS = 2;

    public const int MAX_PARTICIPANTS = 10;

    /** New free conversations an account may open within STARTS_WINDOW_HOURS; leaving or deleting never gives one back */
    public const int STARTS_PER_DAY = 5;

    public const int STARTS_WINDOW_HOURS = 24;

    /** Messages per account across every conversation */
    public const int MESSAGES_PER_MINUTE = 10;

    public const int MESSAGES_PER_HOUR = 60;

    public const int MAX_TITLE_LENGTH = 120;

    /** Days a closed context conversation is kept before the core deletes it */
    public const int CLOSED_RETENTION_DAYS = 180;

    /** Entries of a thread per page, starting from the latest */
    public const int ENTRIES_PER_PAGE = 50;

    /** Conversations of the inbox per page */
    public const int INBOX_PER_PAGE = 20;

    /** The people search answers from this many characters on, with this many people at most */
    public const int PEOPLE_SEARCH_MIN_LENGTH = 2;

    public const int PEOPLE_SEARCH_MAX_LENGTH = 50;

    public const int PEOPLE_SEARCH_LIMIT = 10;

    /** A report's note, and the reason the moderation gives for hiding or withdrawing (core#906) */
    public const int REPORT_NOTE_MAX_LENGTH = 500;

    /** Entries kept on each side of a reported message in its frozen copy */
    public const int REPORT_CONTEXT_ENTRIES = 3;

    /** Reports per account and minute */
    public const int REPORTS_PER_MINUTE = 10;

    public const int REPORTS_PER_HOUR = 60;

    /** Resolved reports and withdrawals that ended go after this many days (core#906) */
    public const int REPORT_RETENTION_DAYS = 180;

    /** How long private messages can be withdrawn from an account, in days */
    public const int RESTRICTION_MIN_DAYS = 1;

    public const int RESTRICTION_MAX_DAYS = 90;
}
