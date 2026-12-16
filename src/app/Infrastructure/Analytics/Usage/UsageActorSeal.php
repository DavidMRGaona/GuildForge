<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics\Usage;

use App\Application\Analytics\DTOs\UsageActorDTO;

/**
 * Seals the actors the core makes (core#943): an HMAC-SHA256 of every field, with a key derived
 * from the application key for this use alone (HKDF with its own context), so an actor a module
 * built (say, with a pseudonym taken from an account's id) is never accepted, and one the core made
 * cannot be changed on its way to a job. A sealed actor holds no secret of its own: it only proves
 * where it came from.
 */
final readonly class UsageActorSeal
{
    private const string CONTEXT = 'usage-analytics.actor.v2';

    private string $key;

    public function __construct(#[\SensitiveParameter] string $appKey)
    {
        $raw = str_starts_with($appKey, 'base64:') ? base64_decode(substr($appKey, 7), true) : $appKey;
        $raw = is_string($raw) && $raw !== '' ? $raw : $appKey;
        // Without an application key, only actors of this process are accepted
        $raw = $raw !== '' ? $raw : random_bytes(32);
        $this->key = hash_hkdf('sha256', $raw, 32, self::CONTEXT);
    }

    public function seal(UsageActorDTO $actor): UsageActorDTO
    {
        return $actor->withSeal($this->mac($actor));
    }

    public function isSealed(UsageActorDTO $actor): bool
    {
        return $actor->seal !== null && hash_equals($this->mac($actor), $actor->seal);
    }

    private function mac(UsageActorDTO $actor): string
    {
        return hash_hmac('sha256', json_encode([
            $actor->measured,
            $actor->pseudonym,
            $actor->audience,
            $actor->origin->value,
            $actor->panel,
            $actor->url,
            $actor->ip,
            $actor->userAgent,
        ], JSON_THROW_ON_ERROR), $this->key);
    }
}
