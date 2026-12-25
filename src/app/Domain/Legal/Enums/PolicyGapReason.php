<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

/**
 * Why the text of a module in the assembled privacy policy cannot be trusted or is missing (core#1285).
 */
enum PolicyGapReason: string
{
    /** Its pieces are invalid or cannot be built: the module says nothing, the core's reserve (if any) stands in */
    case Unreadable = 'unreadable';

    /** Enabled and compatible, but not loaded: its pieces are not known, the core's reserve (if any) stands in */
    case NotLoaded = 'not_loaded';

    /** It may keep data about people and neither offers pieces nor has a reserve: nothing is said about it */
    case NoText = 'no_text';
}
