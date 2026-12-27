<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Exports;

use RuntimeException;
use Throwable;

/**
 * A file of the person that is there and cannot be read whole (core#1155): its source fails, and the copy
 * with it. Never with the file's name nor the exception that said so, whose message may have it.
 */
final class UnreadableAttachmentException extends RuntimeException
{
    public static function cut(): self
    {
        return new self('it does not take what its source says');
    }

    public static function because(Throwable $exception): self
    {
        return new self($exception::class);
    }
}
