<?php

declare(strict_types=1);

namespace App\Domain\Association\Grants\Exceptions;

use App\Domain\Association\Grants\ReceivedGrantRule;
use InvalidArgumentException;

/**
 * A received grant that breaks a rule of the contract (core#1026). `$grantId` says which one, so
 * whoever reads the log finds the row to mend; it is null when the id itself is the problem, since
 * it may be a title. Neither the message nor the properties carry a text or an amount.
 */
final class InvalidReceivedGrantException extends InvalidArgumentException
{
    private function __construct(
        string $message,
        public readonly ReceivedGrantRule $rule,
        public readonly ?string $grantId,
    ) {
        parent::__construct($message);
    }

    /**
     * @param  string|null  $grantId  only a stable id
     */
    public static function breaking(ReceivedGrantRule $rule, ?string $grantId): self
    {
        return new self(sprintf('%s breaks a rule: %s.', $grantId === null ? 'A received grant' : 'The received grant '.$grantId, $rule->value), $rule, $grantId);
    }
}
