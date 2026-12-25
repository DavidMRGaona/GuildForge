<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

use App\Domain\Legal\Enums\LegalTextKind;
use App\Domain\Legal\Enums\LegalVersionReason;
use DateTimeImmutable;

/**
 * One saved version of a legal page (core#1286). `changedBy` is an account id, never a name.
 */
final readonly class LegalPageVersionDTO
{
    public function __construct(
        public string $id,
        public string $page,
        public LegalTextKind $kind,
        public LegalVersionReason $reason,
        public string $content,
        public string $rendered,
        public bool $published,
        public ?string $changedBy,
        public DateTimeImmutable $createdAt,
    ) {}
}
