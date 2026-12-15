<?php

declare(strict_types=1);

namespace App\Infrastructure\Images\Metadata;

use RuntimeException;

/**
 * The structure of an image could not be followed (a segment or chunk running past the end of
 * the file, a missing signature). The message names the format and the problem, never the
 * contents of the file.
 */
final class UnreadableImageException extends RuntimeException
{
    public static function because(string $format, string $reason): self
    {
        return new self("Unreadable {$format} image: {$reason}");
    }
}
