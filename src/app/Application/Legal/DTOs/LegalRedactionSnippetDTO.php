<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

/**
 * A bit of a version around a place that says the datum, to show before covering it (core#1286). It is for the screen
 * and for nothing else: it is never stored nor logged.
 */
final readonly class LegalRedactionSnippetDTO
{
    public function __construct(
        public string $before,
        public string $match,
        public string $after,
        /** Whether this place cuts a word (`que` in `porque`) */
        public bool $cutsWord,
    ) {}
}
