<?php

declare(strict_types=1);

namespace App\Application\Registration\DTOs;

use DateTimeImmutable;

/**
 * That the terms were accepted when creating an account (core#1308): when, and which version of the history was the one
 * in force. Null when it could not be known then: it is never made up.
 */
final readonly class TermsAcceptanceDTO
{
    public function __construct(
        public DateTimeImmutable $acceptedAt,
        public ?string $versionId,
        /** Why the version is not known, as a fixed code that is safe to log */
        public ?string $unknownReason = null,
    ) {}
}
