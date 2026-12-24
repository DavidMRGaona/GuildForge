<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Exceptions;

use RuntimeException;

/**
 * There is no retention period to go by (core#1056). Whoever was about to keep or erase data by it
 * stops: never a default instead, since erasing is not undone. It never carries the cause,
 * whose message may hold what is stored; the log names the reason and the failing class.
 *
 * Almost always because the periods could not be read. The one other reason, `switched_off`, is no
 * failure and is never logged as one: see switchedOff().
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

    /**
     * The period is off on purpose and was asked for with a method that cannot say so (core#1236):
     * RetentionPolicyInterface::formerMembers(), whose callers released before the period could be off
     * already stop here and erase nothing. RetentionPolicyInterface::period() answers `null` instead.
     */
    public static function switchedOff(): self
    {
        return new self('The retention period is switched off.', 'switched_off');
    }
}
