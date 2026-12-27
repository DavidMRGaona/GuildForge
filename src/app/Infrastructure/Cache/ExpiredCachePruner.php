<?php

declare(strict_types=1);

namespace App\Infrastructure\Cache;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Deletes what expired from the tables of every cache store kept in a database, its locks included
 * (core#1170). Laravel only deletes an expired row when somebody asks for the same key again, so the
 * short-lived traces of whoever never comes back (a digest of their address in a rate limit) would
 * stay without end.
 *
 * It looks at the stores configured, not at the one in use: a site that moved to another store may
 * have left rows in the database.
 */
final readonly class ExpiredCachePruner
{
    public const int BATCH = 500;

    /** Where Laravel keeps the locks when the store names no table. */
    private const string DEFAULT_LOCK_TABLE = 'cache_locks';

    public function __construct(
        private Config $config,
        private DatabaseManager $database,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param  int  $now  Unix time: what expired by then goes. One for the whole run, so it always ends
     */
    public function prune(int $now): ExpiredCachePruneResult
    {
        $deleted = 0;
        $failed = 0;

        foreach ($this->tables() as [$connection, $table]) {
            try {
                $deleted += $this->pruneTable($this->database->connection($connection), $table, $now);
            } catch (Throwable $exception) {
                $failed++;
                $this->logger->error('Expired cache rows could not be deleted', [
                    'table' => $table,
                    'exception' => $exception::class,
                ]);
            }
        }

        return new ExpiredCachePruneResult($deleted, $failed);
    }

    private function pruneTable(Connection $connection, string $table, int $now): int
    {
        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return 0;
        }

        $deleted = 0;

        do {
            $keys = $connection->transaction(static function () use ($connection, $table, $now): array {
                // Rows a page is writing are left for the next day: pages write to the cache inside their
                // own transactions, and waiting for them could end in a deadlock. SQLite has no row locks
                $keys = $connection->table($table)
                    ->where('expiration', '<=', $now)
                    ->orderBy('expiration')
                    ->limit(self::BATCH)
                    ->lock('for update skip locked')
                    ->pluck('key')
                    ->all();

                if ($keys !== []) {
                    $connection->table($table)->whereIn('key', $keys)->where('expiration', '<=', $now)->delete();
                }

                return $keys;
            });

            $deleted += count($keys);
        } while (count($keys) === self::BATCH);

        return $deleted;
    }

    /**
     * The tables of the stores with the database driver, taken from the configuration as Laravel does.
     *
     * @return array<string, array{string|null, string}> Connection (null for the default one) and table
     */
    private function tables(): array
    {
        $stores = $this->config->get('cache.stores');
        $tables = [];

        foreach (is_array($stores) ? $stores : [] as $store) {
            if (! is_array($store) || ($store['driver'] ?? null) !== 'database') {
                continue;
            }

            $connection = $this->name($store['connection'] ?? null);

            foreach ([
                [$connection, $this->name($store['table'] ?? null)],
                [$this->name($store['lock_connection'] ?? null) ?? $connection, $this->name($store['lock_table'] ?? null) ?? self::DEFAULT_LOCK_TABLE],
            ] as [$on, $table]) {
                if ($table !== null) {
                    // Two stores may share a table
                    $tables[($on ?? $this->database->getDefaultConnection()).'|'.$table] = [$on, $table];
                }
            }
        }

        return $tables;
    }

    private function name(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
