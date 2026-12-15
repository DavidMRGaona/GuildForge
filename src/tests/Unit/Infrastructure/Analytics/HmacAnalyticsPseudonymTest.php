<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Analytics;

use App\Application\Analytics\Services\AnalyticsPseudonymInterface;
use App\Infrastructure\Analytics\HmacAnalyticsPseudonym;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class HmacAnalyticsPseudonymTest extends TestCase
{
    private const string KEY = 'base64:AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=';

    public function test_the_same_seed_gives_the_same_pseudonym_all_day(): void
    {
        $pseudonym = new HmacAnalyticsPseudonym(self::KEY);
        $seed = $pseudonym->newSeed();

        $this->assertSame(
            $pseudonym->of($seed, new DateTimeImmutable('2026-12-15 00:00:01')),
            $pseudonym->of($seed, new DateTimeImmutable('2026-12-15 23:59:59')),
        );
    }

    public function test_another_day_gives_another_pseudonym(): void
    {
        $pseudonym = new HmacAnalyticsPseudonym(self::KEY);
        $seed = $pseudonym->newSeed();

        $this->assertNotSame(
            $pseudonym->of($seed, new DateTimeImmutable('2026-12-15')),
            $pseudonym->of($seed, new DateTimeImmutable('2026-12-16')),
        );
    }

    public function test_another_seed_or_another_key_gives_another_pseudonym(): void
    {
        $pseudonym = new HmacAnalyticsPseudonym(self::KEY);
        $day = new DateTimeImmutable('2026-12-15');

        $this->assertNotSame($pseudonym->of('seed-a', $day), $pseudonym->of('seed-b', $day));
        $this->assertNotSame(
            $pseudonym->of('seed-a', $day),
            (new HmacAnalyticsPseudonym('base64:'.base64_encode(str_repeat('k', 32))))->of('seed-a', $day),
        );
    }

    public function test_it_is_short_enough_for_umami_and_carries_neither_seed_nor_key(): void
    {
        $pseudonym = new HmacAnalyticsPseudonym(self::KEY);
        $seed = $pseudonym->newSeed();
        $value = $pseudonym->of($seed, new DateTimeImmutable('2026-12-15'));

        $this->assertMatchesRegularExpression('/^[0-9a-f]{'.AnalyticsPseudonymInterface::LENGTH.'}$/D', $value);
        $this->assertStringNotContainsString($value, $seed);
        $this->assertNotSame($seed, $value);
    }

    public function test_it_is_not_a_plain_hash_of_the_seed_and_day(): void
    {
        $pseudonym = new HmacAnalyticsPseudonym(self::KEY);

        $this->assertNotSame(
            substr(hash('sha256', 'seed|2026-12-15'), 0, AnalyticsPseudonymInterface::LENGTH),
            $pseudonym->of('seed', new DateTimeImmutable('2026-12-15')),
        );
    }

    public function test_seeds_are_random(): void
    {
        $pseudonym = new HmacAnalyticsPseudonym(self::KEY);

        $this->assertNotSame($pseudonym->newSeed(), $pseudonym->newSeed());
        $this->assertSame(64, strlen($pseudonym->newSeed()));
    }
}
