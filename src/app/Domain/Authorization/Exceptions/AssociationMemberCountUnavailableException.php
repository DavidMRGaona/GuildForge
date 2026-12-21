<?php

declare(strict_types=1);

namespace App\Domain\Authorization\Exceptions;

use RuntimeException;

/**
 * How many association members there are could not be told (core#1017). Never answered as a 0:
 * whoever shows the figure hides it instead. It never carries the cause, whose message may hold
 * what a person entered; the log names the failing class and the reason.
 */
final class AssociationMemberCountUnavailableException extends RuntimeException
{
    public static function providerFailed(): self
    {
        return new self('The module that keeps the members register could not count the association members.');
    }

    public static function providerAnswerInvalid(): self
    {
        return new self('The module that keeps the members register answered a count that is not one.');
    }

    public static function providerUnusable(): self
    {
        return new self('The module that keeps the members register could not be asked: its provider cannot be used, or more than one module offers one.');
    }

    public static function membersUnreadable(): self
    {
        return new self('The holders of the association member role could not be read.');
    }

    public static function roleRequiresTwoFactor(): self
    {
        return new self('The association member role requires two-factor authentication, so its holders cannot be counted as members.');
    }
}
