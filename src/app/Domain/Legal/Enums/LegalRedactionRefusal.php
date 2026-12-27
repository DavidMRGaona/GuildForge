<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

/**
 * Why a datum is not looked for or not covered in the versions of a legal text (core#1286).
 */
enum LegalRedactionRefusal: string
{
    case TooShort = 'too_short';
    case TooLong = 'too_long';
    case NothingMarked = 'nothing_marked';
    case Changed = 'changed';
    case TooManyPlaces = 'too_many_places';
    case Impersonating = 'impersonating';
    case NotAllowed = 'not_allowed';
    case Unavailable = 'unavailable';
}
