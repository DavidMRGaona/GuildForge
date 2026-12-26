<?php

declare(strict_types=1);

namespace App\Domain\Legal\Exceptions;

use RuntimeException;

/**
 * The history of the legal pages cannot be written now, so the change is not saved either (core#1286).
 */
final class LegalHistoryNotWritableException extends RuntimeException
{
    private bool $impersonating = false;

    public static function impersonating(): self
    {
        $exception = new self('The legal pages are not changed while impersonating.');
        $exception->impersonating = true;

        return $exception;
    }

    public function isImpersonation(): bool
    {
        return $this->impersonating;
    }

    public static function unavailable(): self
    {
        return new self('The version of the legal page could not be written.');
    }
}
