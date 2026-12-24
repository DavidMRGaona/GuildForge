<?php

declare(strict_types=1);

namespace App\Domain\AccountDeletion\Exceptions;

use App\Domain\AccountDeletion\Enums\AccountDeletionRefusal;
use RuntimeException;

/** The account stays as it is (core#1057). Carries the reason and what fails, never the account. */
final class AccountDeletionRefusedException extends RuntimeException
{
    /**
     * @param  list<string>  $failedSources
     */
    private function __construct(
        public readonly AccountDeletionRefusal $reason,
        /** Personal data sources (or modules) that fail, when that is the reason */
        public readonly array $failedSources,
    ) {
        parent::__construct('The account deletion was refused: '.$reason->value.'.');
    }

    /**
     * @param  list<string>  $failedSources
     */
    public static function because(AccountDeletionRefusal $reason, array $failedSources = []): self
    {
        return new self($reason, $failedSources);
    }
}
