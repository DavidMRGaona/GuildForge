<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Exceptions;

use RuntimeException;

/**
 * The retention periods could not be read (core#1056). Whoever was about to keep or erase data by
 * them stops: never a default instead, since erasing is not undone. It never carries the cause,
 * whose message may hold what is stored; the log names the reason and the failing class.
 */
final class RetentionPolicyUnavailableException extends RuntimeException
{
    private function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }

    /** The stored choice could not be read at all (database, cache) */
    public static function unreadable(): self
    {
        return new self('The retention periods could not be read.', 'unreadable');
    }

    /** The stored choice was read but cannot be trusted: not the expected shape, or out of bounds */
    public static function malformed(): self
    {
        return new self('The stored retention periods are not valid.', 'malformed');
    }
}
