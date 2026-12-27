<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

use App\Domain\Legal\Enums\LegalTemplateState;

/**
 * The text of a legal page next to the template the site offers now (core#1307).
 */
final readonly class LegalTemplateStatusDTO
{
    public function __construct(
        public LegalTemplateState $state,
        /** The version of the template of now */
        public int $version,
        /** The association chose its own text over this version of the template */
        public bool $kept,
    ) {}

    /**
     * Whether the panel tells of it: there is something to look at and nobody has put it aside.
     */
    public function hasNotice(): bool
    {
        return $this->state->asksForAttention() && ! $this->kept;
    }
}
