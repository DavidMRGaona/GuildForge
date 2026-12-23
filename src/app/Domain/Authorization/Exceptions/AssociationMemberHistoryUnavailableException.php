<?php

declare(strict_types=1);

namespace App\Domain\Authorization\Exceptions;

use RuntimeException;

/**
 * The association member history could not be read (core#1022): a fault, unlike what the history
 * simply does not know (MemberHistoryGap). Never answered as «not a member» or a 0, and whoever
 * keeps figures from an earlier answer keeps them. It never carries the cause, whose message may
 * hold what a person entered; the log names the failing class and the reason.
 */
final class AssociationMemberHistoryUnavailableException extends RuntimeException
{
    public static function providerFailed(): self
    {
        return new self('The module that keeps the members register could not read its history.');
    }

    public static function providerAnswerInvalid(): self
    {
        return new self('The module that keeps the members register answered a history that cannot be right.');
    }

    public static function providerUnusable(): self
    {
        return new self('The module that keeps the members register could not be asked for its history: its provider cannot be used, or more than one module offers one.');
    }

    public static function historyUnreadable(): self
    {
        return new self('The accounts or the history of the association member role could not be read.');
    }

    public static function roleRequiresTwoFactor(): self
    {
        return new self('The association member role requires two-factor authentication, so its holders cannot be taken for members.');
    }
}
