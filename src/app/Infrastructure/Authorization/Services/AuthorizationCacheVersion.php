<?php

declare(strict_types=1);

namespace App\Infrastructure\Authorization\Services;

use Illuminate\Support\Facades\Date;

/**
 * The authorization cache version tokens as read by the current request (or queue job), and the
 * roles and permissions read with them.
 *
 * Bound as a scoped instance: Laravel drops it when a new request or job starts, so a token
 * and an answer are read at most once per lifecycle and never carried over by a long-running
 * worker.
 */
final class AuthorizationCacheVersion
{
    /**
     * How long answers are remembered, for a process that never starts another request or job: all
     * of them go a minute after the first one, so it goes back to the cache, whose entries expire,
     * and one that asks about every account does not hold them all until it ends.
     */
    public const int LOOKUPS_TTL = 60;

    public ?string $token = null;

    /** @var array<int|string, string> Each user's own token, by user id */
    public array $userTokens = [];

    /**
     * By user id and then by cache key, which carries both tokens: an answer read under an
     * earlier token is never found under the next one.
     *
     * @var array<int|string, array<string, list<string>>>
     */
    private array $lookups = [];

    /** When the first of the answers held now was remembered */
    private int $rememberedSince = 0;

    /**
     * The names already read under this key, or null when they have to be read again.
     *
     * @return list<string>|null
     */
    public function lookup(int|string $userId, string $key): ?array
    {
        // The distance, so a clock set back does not make them last longer
        if ($this->lookups !== [] && abs(Date::now()->getTimestamp() - $this->rememberedSince) >= self::LOOKUPS_TTL) {
            $this->forgetLookups();
        }

        return $this->lookups[$userId][$key] ?? null;
    }

    /**
     * Only what the cache holds under this key, never what was read inside an open transaction.
     *
     * @param  list<string>  $names
     */
    public function remember(int|string $userId, string $key, array $names): void
    {
        if ($this->lookups === []) {
            $this->rememberedSince = Date::now()->getTimestamp();
        }

        $this->lookups[$userId][$key] = $names;
    }

    public function forgetLookups(): void
    {
        $this->lookups = [];
    }

    public function forgetLookupsOf(int|string $userId): void
    {
        unset($this->lookups[$userId]);
    }
}
