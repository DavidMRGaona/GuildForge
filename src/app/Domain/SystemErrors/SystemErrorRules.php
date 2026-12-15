<?php

declare(strict_types=1);

namespace App\Domain\SystemErrors;

/**
 * Limits of the server errors log (core#955).
 */
final class SystemErrorRules
{
    /** Notices of new or returned errors within one hour; past it, one «many new errors» notice */
    public const int NOTICES_PER_HOUR = 10;

    /** Resolved or ignored errors not seen again for this many days are deleted */
    public const int PRUNE_AFTER_DAYS = 90;

    /** Hour of the display zone at which the daily «still happening» summary goes out */
    public const string SUMMARY_TIME = '09:00';

    /** Errors listed one by one in the daily summary; the rest are counted */
    public const int SUMMARY_LINES = 20;

    /** Errors claimed by one sweep at most; the next one takes the rest */
    public const int SWEEP_BATCH = 500;

    /** Module of the files that belong to no module */
    public const string CORE_MODULE = 'core';

    public const int MAX_CLASS_LENGTH = 255;

    public const int MAX_FILE_LENGTH = 255;

    public const int MAX_MODULE_LENGTH = 64;

    public const int MAX_CONTEXT_LENGTH = 255;
}
