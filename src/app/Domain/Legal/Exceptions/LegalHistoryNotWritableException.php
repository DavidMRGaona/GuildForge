<?php

declare(strict_types=1);

namespace App\Domain\Legal\Exceptions;

use RuntimeException;

/**
 * The history of the legal pages cannot be written now, so the change is not saved either (core#1286).
 */
final class LegalHistoryNotWritableException extends RuntimeException
{
    public static function impersonating(): self
    {
        return new self('The legal pages are not changed while impersonating.');
    }

    public static function unavailable(): self
    {
        return new self('The version of the legal page could not be written.');
    }
}
