<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

/**
 * What comparing a site's saved privacy policy with the template found (core#1061).
 */
enum TemplateDiffOutcome: string
{
    /** Lines were added, removed or changed */
    case Differences = 'differences';

    /** The words are the same: only the formatting or the links differ, which a text comparison cannot show */
    case FormattingOnly = 'formatting_only';

    /** Nothing differs */
    case Identical = 'identical';

    /** One of the texts is too long to compare here */
    case TooLong = 'too_long';

    /** The site has no saved text, so there is nothing to compare */
    case NoSavedText = 'no_saved_text';
}
