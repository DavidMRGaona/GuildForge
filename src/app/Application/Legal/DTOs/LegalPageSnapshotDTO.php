<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

use App\Domain\Legal\Enums\LegalTextKind;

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
        /** Whose text it is, which also decides the language its labels are filled in */
        public LegalTextKind $kind = LegalTextKind::Own,
    ) {}

    /**
     * What is stored, to know whether somebody changed it since a page was opened.
     */
    public function fingerprint(): string
    {
        return hash('sha256', (string) json_encode([$this->content, $this->published]));
    }
}
