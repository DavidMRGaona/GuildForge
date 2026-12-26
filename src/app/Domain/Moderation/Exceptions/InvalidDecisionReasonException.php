<?php

declare(strict_types=1);

namespace App\Domain\Moderation\Exceptions;

use InvalidArgumentException;

/**
 * A reason nobody could read, or longer than what is kept. It never carries the reason itself.
 */
final class InvalidDecisionReasonException extends InvalidArgumentException
{
    public static function blank(): self
    {
        return new self('A decision somebody is told of needs a reason.');
    }

    public static function tooLong(int $limit): self
    {
        return new self("The reason of a decision has {$limit} characters at most.");
    }
}
