<?php

declare(strict_types=1);

namespace App\Application\SystemErrors\DTOs;

/**
 * What one sweep of pending server error notices did (core#955).
 */
final readonly class SystemErrorSweepDTO
{
    /**
     * @param  int  $told  Errors told one by one
     * @param  int  $grouped  Errors past the hourly limit, covered by the «many new errors» notice
     * @param  bool  $groupedNotice  Whether that notice went out in this sweep (at most one an hour)
     */
    public function __construct(
        public int $told,
        public int $grouped,
        public bool $groupedNotice,
    ) {}
}
