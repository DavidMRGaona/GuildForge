<?php

declare(strict_types=1);

namespace App\Infrastructure\Media\Exceptions;

use RuntimeException;

/**
 * A profile picture nobody uses is still published (core#1092). Says why, never which: the message ends in
 * the failed jobs.
 */
final class ProfilePictureNotDeletedException extends RuntimeException
{
    public static function storeRefused(): self
    {
        return new self('The image store did not delete a profile picture.');
    }

    public static function storeFailed(string $reason): self
    {
        return new self('The image store failed deleting a profile picture ('.$reason.').');
    }

    public static function useUnknown(string $reason): self
    {
        return new self('Whether a profile picture is still in use could not be checked ('.$reason.').');
    }
}
