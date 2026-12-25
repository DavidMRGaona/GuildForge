<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

/**
 * Why the text of a module in the assembled privacy policy cannot be trusted or is missing (core#1285).
 */
enum PolicyGapReason: string
{
    /** Its pieces are invalid or cannot be built: the module says nothing now, the copy kept of what it said or the core's reserve (if any) stands in */
    case Unreadable = 'unreadable';

    /** Enabled and compatible, but not loaded: its pieces are not known, the copy kept or the core's reserve (if any) stands in */
    case NotLoaded = 'not_loaded';

    /** There is a copy of what it said, or nobody can tell, and it cannot be read (core#1288): the core's reserve (if any) stands in, and may say less */
    case KeptTextUnreadable = 'kept_text_unreadable';

    /** The copy kept is of an earlier version than the one installed, or the module runs and no longer says anything (core#1288): the copy stands in, and what the module does now may be missing from it */
    case KeptTextOutdated = 'kept_text_outdated';

    /** It may keep data about people and has no pieces, no copy that can be read and no reserve: nothing is said about it */
    case NoText = 'no_text';
}
