<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use DateTimeImmutable;

/**
 * Copies that could not be prepared lately (core#1058), for the administration: when the last one was
 * asked for and which sources fail, by key. Never whose they were.
 */
final readonly class DataExportFailuresDTO
{
    /**
     * @param  list<string>  $sources  empty when no source was to blame (the disk, the queue)
     */
    public function __construct(
        public DateTimeImmutable $lastAt,
        public array $sources,
    ) {}
}
