<?php

declare(strict_types=1);

namespace App\Domain\AccountDeletion\Exceptions;

use App\Domain\AccountDeletion\Enums\AccountDeletionRefusal;
use RuntimeException;

/** The account stays as it is (core#1057). Carries the reason only, never the account. */
final class AccountDeletionRefusedException extends RuntimeException
{
    private function __construct(public readonly AccountDeletionRefusal $reason)
    {
        parent::__construct('The account deletion was refused: '.$reason->value.'.');
    }

    public static function because(AccountDeletionRefusal $reason): self
    {
        return new self($reason);
    }
}
