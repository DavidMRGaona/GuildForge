<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use DateTimeImmutable;

/**
 * The process ended in the middle of a personal data source (core#1093): out of memory or of time. Which
 * source and when, never whose data it was.
 */
final readonly class UnfinishedReadingDTO
{
    public function __construct(
        public string $source,
        public DateTimeImmutable $at,
    ) {}
}
