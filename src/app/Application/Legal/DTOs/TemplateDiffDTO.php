<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

use App\Domain\Legal\Enums\TemplateDiffOutcome;

/**
 * The saved privacy policy against the template, as plain text lines (core#1061). Each line is
 * `same`, `removed` (only in the saved text), `added` (only in the template) or `gap` (a run of
 * unchanged lines left out; `text` is how many). Text only: never HTML of either side.
 */
final readonly class TemplateDiffDTO
{
    /**
     * @param  list<array{type: 'same'|'removed'|'added'|'gap', text: string}>  $lines
     */
    public function __construct(
        public TemplateDiffOutcome $outcome,
        public array $lines = [],
    ) {}
}
