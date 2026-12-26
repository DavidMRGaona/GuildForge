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

    /** Why, as a fixed code that is safe to log: `unavailable`, `unreadable` or `impersonating` */
    public string $reason = 'unavailable';

    public static function impersonating(): self
    {
        $exception = new self('The legal pages are not changed while impersonating.');
        $exception->impersonating = true;
        $exception->reason = 'impersonating';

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

    /**
     * A label of the page (a period, a data of the analytics tool, the cookies) could not be read now.
     */
    public static function unreadable(): self
    {
        $exception = new self('A label of the legal page could not be read.');
        $exception->reason = 'unreadable';

        return $exception;
    }
}
