<?php

declare(strict_types=1);

namespace App\Domain\Legal\Text;

use App\Domain\Legal\Enums\LegalDiffKind;

/**
 * A piece of text of a paragraph, and what it did between two versions.
 */
final readonly class LegalDiffSegment
{
    public function __construct(
        public LegalDiffKind $kind,
        public string $text,
    ) {}
}
