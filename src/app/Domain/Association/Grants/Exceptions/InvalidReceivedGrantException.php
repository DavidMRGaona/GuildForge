<?php

declare(strict_types=1);

namespace App\Domain\Association\Grants\Exceptions;

use InvalidArgumentException;

/**
 * A received grant that breaks the contract (core#1026). Its message names the rule, never the value
 * given.
 */
final class InvalidReceivedGrantException extends InvalidArgumentException
{
    public static function unstableId(): self
    {
        return new self('A received grant needs a stable id.');
    }

    public static function withoutGrantor(): self
    {
        return new self('A received grant says who gives it.');
    }

    public static function withoutReference(): self
    {
        return new self('A received grant says which call it is of.');
    }

    public static function invalidDay(): self
    {
        return new self('A received grant was awarded on a calendar day, YYYY-MM-DD.');
    }

    public static function nothingAwarded(): self
    {
        return new self('What was awarded is above zero.');
    }

    public static function negativeAmount(): self
    {
        return new self('What was received or returned cannot be negative.');
    }
}
