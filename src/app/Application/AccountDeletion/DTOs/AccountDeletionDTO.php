<?php

declare(strict_types=1);

namespace App\Application\AccountDeletion\DTOs;

use App\Domain\AccountDeletion\Enums\AccountDeletionReason;
use DateTimeImmutable;

/** An account waiting to be anonymized (core#1057) */
final readonly class AccountDeletionDTO
{
    public function __construct(
        /** Of the request, never the account's: it is in the link that cancels it */
        public string $id,
        public string $userId,
        public AccountDeletionReason $reason,
        public DateTimeImmutable $requestedAt,
        /** Until then it can be cancelled; fixed when it was asked for */
        public DateTimeImmutable $dueAt,
    ) {}
}
