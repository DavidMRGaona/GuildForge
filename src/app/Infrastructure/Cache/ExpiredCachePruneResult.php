<?php

declare(strict_types=1);

namespace App\Infrastructure\Cache;

final readonly class ExpiredCachePruneResult
{
    /**
     * @param  int  $deleted  Rows deleted, locks included
     * @param  int  $failed  Tables that could not be cleaned
     */
    public function __construct(
        public int $deleted,
        public int $failed,
    ) {}
}
