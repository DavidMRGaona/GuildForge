<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

use App\Domain\Legal\Enums\LegalTextKind;
use App\Domain\Legal\Enums\LegalVersionReason;
use DateTimeImmutable;

/**
 * One version of a legal page with its two texts (core#1286): what was written (with its labels) and what the page
 * showed. Only for the screens that open a single version, never for a list.
 */
final readonly class LegalPageVersionTextsDTO
{
    public function __construct(
        public string $id,
        public string $page,
        public LegalTextKind $kind,
        public LegalVersionReason $reason,
        public bool $published,
        public ?string $changedBy,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $redactedAt,
        public string $content,
        public string $rendered,
    ) {}
}
