<?php

declare(strict_types=1);

namespace App\Infrastructure\Services;

use App\Application\Services\VerificationLinkLimiterInterface;
use Illuminate\Cache\RateLimiter;

/**
 * The counters live in the application cache through Laravel's rate limiter, one per window.
 *
 * Taking a link hits the minute counter first: the cache increments it atomically, so of two
 * requests at once only one gets past it, and that one alone checks and hits the hour and day
 * counters. A request refused there has used the minute, which costs nothing since it was refused.
 */
final readonly class VerificationLinkLimiter implements VerificationLinkLimiterInterface
{
    private const string PREFIX = 'verification-link';

    private const int MINUTE = 60;

    private const int HOUR = 3600;

    private const int DAY = 86400;

    public function __construct(
        private RateLimiter $limiter,
    ) {}

    public function secondsUntilAvailable(string $userId): int
    {
        $wait = 0;

        foreach ($this->windows() as [$window, $max]) {
            $key = $this->key($window, $userId);

            if ($this->limiter->tooManyAttempts($key, $max)) {
                $wait = max($wait, $this->limiter->availableIn($key), 1);
            }
        }

        return $wait;
    }

    public function take(string $userId): int
    {
        if ($this->limiter->hit($this->key('minute', $userId), self::MINUTE) > self::PER_MINUTE) {
            return max(1, $this->secondsUntilAvailable($userId));
        }

        foreach ($this->windows() as [$window, $max]) {
            if ($window !== 'minute' && $this->limiter->tooManyAttempts($this->key($window, $userId), $max)) {
                return max(1, $this->secondsUntilAvailable($userId));
            }
        }

        $this->limiter->hit($this->key('hour', $userId), self::HOUR);
        $this->limiter->hit($this->key('day', $userId), self::DAY);

        return 0;
    }

    public function record(string $userId): void
    {
        $this->limiter->hit($this->key('minute', $userId), self::MINUTE);
        $this->limiter->hit($this->key('hour', $userId), self::HOUR);
        $this->limiter->hit($this->key('day', $userId), self::DAY);
    }

    /**
     * @return list<array{0: string, 1: int}> Window and the links it allows
     */
    private function windows(): array
    {
        return [
            ['minute', self::PER_MINUTE],
            ['hour', self::PER_HOUR],
            ['day', self::PER_DAY],
        ];
    }

    private function key(string $window, string $userId): string
    {
        return self::PREFIX.':'.$window.':'.mb_strtolower($userId);
    }
}
