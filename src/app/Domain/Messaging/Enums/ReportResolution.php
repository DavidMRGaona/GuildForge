<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Enums;

/**
 * How the moderation resolved a report (core#906); an open report has none.
 */
enum ReportResolution: string
{
    /** The message was hidden: its text is gone, its author sees why */
    case Hidden = 'hidden';

    /** Nothing to do */
    case NoAction = 'no_action';
}
