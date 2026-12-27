<?php

declare(strict_types=1);

namespace App\Console\Commands\Storage;

use App\Infrastructure\Cache\ExpiredCachePruner;
use Illuminate\Console\Command;

/**
 * Deletes the rows of the database cache that expired, and its expired locks (core#1170). Runs daily.
 */
final class PruneExpiredCacheCommand extends Command
{
    protected $signature = 'cache:prune-expired';

    protected $description = 'Delete the expired rows of the cache kept in the database';

    public function handle(ExpiredCachePruner $pruner): int
    {
        $result = $pruner->prune(now()->getTimestamp());

        if ($result->failed > 0) {
            $this->error("{$result->failed} cache tables could not be cleaned; see the log.");
        }

        $this->info("Deleted {$result->deleted} expired cache rows.");

        return $result->failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
