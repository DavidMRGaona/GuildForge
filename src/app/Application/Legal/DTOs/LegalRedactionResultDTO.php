<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

/**
 * What covering the chosen places did (core#1286). Never carries the datum.
 */
final readonly class LegalRedactionResultDTO
{
    public function __construct(
        public int $places,
        public int $versions,
    ) {}
}
