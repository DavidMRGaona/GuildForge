<?php

declare(strict_types=1);

namespace App\Infrastructure\Services;

use Illuminate\Support\Facades\Date;

/**
 * The settings cache version as read by the current request (or queue job), and the values read
 * with it.
 *
 * Bound as a scoped instance: Laravel drops it when a new request or job starts, so both are
 * read at most once per lifecycle and never carried over by a long-running worker.
 */
final class SettingsCacheVersion
{
    /**
     * How long the values are remembered, for a process that never starts another request or job:
     * it goes back to the cache, whose entry expires, instead of keeping them for good.
     */
    public const int VALUES_TTL = 60;

    public ?string $token = null;

    /**
     * True from a write until its commit renews the version: meanwhile this request reads the
     * table, so it sees its own write and never caches a row that may still be rolled back.
     * A rollback leaves it set until the request ends, which only costs uncached reads.
     */
    public bool $pendingWrite = false;

    /** @var array<string, string|null>|null */
    private ?array $values = null;

    private int $valuesReadAt = 0;

    /**
     * The values already read under this version, or null when they have to be read again.
     *
     * @return array<string, string|null>|null
     */
    public function values(): ?array
    {
        // The distance, so a clock set back does not make them last longer
        if ($this->values !== null && abs(Date::now()->getTimestamp() - $this->valuesReadAt) >= self::VALUES_TTL) {
            $this->values = null;
        }

        return $this->values;
    }

    /**
     * Only what came from the cache under this version, never rows of an open transaction.
     *
     * @param  array<string, string|null>  $values
     * @return array<string, string|null>
     */
    public function remember(array $values): array
    {
        $this->valuesReadAt = Date::now()->getTimestamp();

        return $this->values = $values;
    }

    public function forgetValues(): void
    {
        $this->values = null;
    }
}
