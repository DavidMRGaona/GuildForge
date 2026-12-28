<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

/**
 * What came of checking whether the applied privacy policy still fits the site (core#1287).
 */
enum PolicyReviewOutcome
{
    /** The site shows its own text, or never applied an assembled one: there is nothing to check */
    case NotInUse;

    /** What was found is noted */
    case Done;

    /** It could not be known now. What was known stays */
    case Unknown;

    /** The policy was applied again, or changed for the own text, while it was being checked: nothing is noted */
    case Outdated;
}
