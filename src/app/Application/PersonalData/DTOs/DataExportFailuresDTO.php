<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use DateTimeImmutable;

/**
 * Copies that could not be prepared lately (core#1058), for the administration: when the last one was
 * asked for, which sources fail and which were being read when the process died (core#1093), by key. Never
 * whose they were.
 */
final readonly class DataExportFailuresDTO
{
    /**
     * @param  list<string>  $sources  empty when no source was to blame (the disk, the queue)
     * @param  list<string>  $stoppedAt  they may be right, and hold too much of somebody: out of memory or of time
     */
    public function __construct(
        public DateTimeImmutable $lastAt,
        public array $sources,
        public array $stoppedAt = [],
    ) {}
}
