<?php

declare(strict_types=1);

namespace App\Domain\Media\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The media catalog could not answer reliably; nothing it returned (or did not return) can be trusted.
 */
final class MediaCatalogUnavailableException extends RuntimeException
{
    private bool $permanent = false;

    public static function because(string $reason, ?Throwable $previous = null): self
    {
        return new self('Media catalog unavailable: '.$reason, 0, $previous);
    }

    /**
     * A refusal that asking again will not change (a missing file, an unscoped store, an
     * impersonation): callers that retry give up at once.
     */
    public static function refused(string $reason, ?Throwable $previous = null): self
    {
        $exception = new self('Media catalog refused: '.$reason, 0, $previous);
        $exception->permanent = true;

        return $exception;
    }

    public function isPermanent(): bool
    {
        return $this->permanent;
    }
}
