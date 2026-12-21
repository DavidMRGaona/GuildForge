<?php

declare(strict_types=1);

namespace App\Domain\Association\Fees\Exceptions;

use InvalidArgumentException;

/**
 * A fee that breaks the contract (core#1018). Its message names the rule, never the value given.
 */
final class InvalidFeeException extends InvalidArgumentException
{
    public static function withoutLabel(): self
    {
        return new self('A fee needs a label.');
    }

    public static function emptyMemberType(): self
    {
        return new self('A fee member type, when given, cannot be empty.');
    }

    public static function negativeAmount(): self
    {
        return new self('A fee amount cannot be negative.');
    }

    public static function invalidCurrency(): self
    {
        return new self('A fee currency must be an ISO 4217 code of three capital letters.');
    }
}
