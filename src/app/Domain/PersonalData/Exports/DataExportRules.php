<?php

declare(strict_types=1);

namespace App\Domain\PersonalData\Exports;

/**
 * Technical limits of «Descargar mis datos» (core#1058), fixed in the code: the legal periods are the
 * ones configured in «Privacidad».
 */
final class DataExportRules
{
    /** One copy at most within these hours, counted from when it was asked for */
    public const int INTERVAL_HOURS = 24;

    /** How long a copy can be downloaded once ready; then the file and its row go */
    public const int LIFETIME_DAYS = 7;

    /** A request nobody finished in this time was lost with its job: it is given up and the person told */
    public const int ABANDONED_AFTER_HOURS = 24;

    /** What the person's files may take in a copy, all together (core#1155); the rest is named, not included */
    public const int MAX_ATTACHMENT_BYTES = 200 * 1024 * 1024;

    /** Files no request knows about go after this time, longer than any copy takes to be prepared */
    public const int ORPHAN_AFTER_MINUTES = 120;
}
