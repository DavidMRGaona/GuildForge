<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

use App\Domain\Legal\Enums\LegalTemplateRefusal;

/**
 * What came of applying a template (core#1307): the page as it was written, read inside the transaction that wrote it, or
 * why it was not.
 */
final readonly class LegalTemplateApplicationDTO
{
    private function __construct(
        public ?LegalPageSnapshotDTO $text,
        public ?LegalTemplateRefusal $refusal,
    ) {}

    public static function applied(LegalPageSnapshotDTO $text): self
    {
        return new self($text, null);
    }

    public static function refused(LegalTemplateRefusal $refusal): self
    {
        return new self(null, $refusal);
    }
}
