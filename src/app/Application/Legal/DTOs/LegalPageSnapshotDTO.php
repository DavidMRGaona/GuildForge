<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

/**
 * What a legal page holds at a moment: its text as written and whether it is published (core#1286).
 */
final readonly class LegalPageSnapshotDTO
{
    public function __construct(
        public string $content,
        public bool $published,
        /** The page as it shows that text, when it was worked out before something else changed (null: worked out when it is kept) */
        public ?string $rendered = null,
    ) {}
}
