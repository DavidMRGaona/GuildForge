<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics;

use App\Application\Analytics\Services\AnalyticsPseudonymInterface;
use DateTimeInterface;

/**
 * HMAC-SHA256 of the seed and the date, with a key derived from the application key for this use
 * alone (HKDF with its own context), so the pseudonym reveals neither the seed nor the key and no
 * other use of the key can produce it (core#942).
 */
final readonly class HmacAnalyticsPseudonym implements AnalyticsPseudonymInterface
{
    private const string CONTEXT = 'usage-analytics.pseudonym.v1';

    private string $key;

    public function __construct(#[\SensitiveParameter] string $appKey)
    {
        $raw = str_starts_with($appKey, 'base64:') ? base64_decode(substr($appKey, 7), true) : $appKey;
        $raw = is_string($raw) && $raw !== '' ? $raw : $appKey;
        // Without an application key nothing can be linked: a key of this process alone
        $raw = $raw !== '' ? $raw : random_bytes(32);

        $this->key = hash_hkdf('sha256', $raw, 32, self::CONTEXT);
    }

    public function newSeed(): string
    {
        return bin2hex(random_bytes(32));
    }

    public function of(#[\SensitiveParameter] string $seed, DateTimeInterface $day): string
    {
        return substr(hash_hmac('sha256', $seed.'|'.$day->format('Y-m-d'), $this->key), 0, self::LENGTH);
    }
}
