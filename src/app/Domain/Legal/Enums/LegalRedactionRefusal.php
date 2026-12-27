<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

/**
 * Why a datum is not covered in a version of a legal text (core#1286).
 */
enum LegalRedactionRefusal: string
{
    case TooShort = 'too_short';
    case TooLong = 'too_long';
    case NotFound = 'not_found';
    case UnsafePlace = 'unsafe_place';
    case AmbiguousNumber = 'ambiguous_number';
    case Impersonating = 'impersonating';
    case NotAllowed = 'not_allowed';
    case Unavailable = 'unavailable';
    case VersionNotFound = 'version_not_found';
    case LatestVersion = 'latest_version';
}
