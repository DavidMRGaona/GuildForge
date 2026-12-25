<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

/**
 * What asking a module what it says in the privacy policy did to the copy kept of it (core#1288).
 */
enum PolicyPiecesReviewOutcome: string
{
    /** The copy is new or changed */
    case Kept = 'kept';

    /** The copy says that already, or there is none and none is needed */
    case Unchanged = 'unchanged';

    /** The module says it keeps nothing about people, and had a copy */
    case Forgotten = 'forgotten';

    /** The module cannot be read, or says nothing that can be kept: the copy, if any, stays as it was */
    case Refused = 'refused';

    /** Not installed: there is nothing to ask */
    case NotInstalled = 'not_installed';
}
