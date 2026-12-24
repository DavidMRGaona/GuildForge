<?php

declare(strict_types=1);

namespace App\Domain\AccountDeletion\ValueObjects;

use DateTimeImmutable;

/** The warning sent to an account nobody uses (core#1060) */
final readonly class InactivityNotice
{
    public function __construct(
        public DateTimeImmutable $sentAt,
        /** The day it was told it would be deactivated: never earlier */
        public DateTimeImmutable $leavesAt,
        /** The provider said later that it did not arrive, so nobody was warned */
        public bool $undelivered = false,
    ) {}
}
