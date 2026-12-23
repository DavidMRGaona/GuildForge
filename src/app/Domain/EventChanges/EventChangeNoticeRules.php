<?php

declare(strict_types=1);

namespace App\Domain\EventChanges;

/**
 * The rules of the notices about a changed event (core#1027).
 */
final class EventChangeNoticeRules
{
    /**
     * How long after the last edit the notice waits: every edit starts it again, so a few
     * corrections in a row give one notice, and none when everything ends as it was.
     */
    public const int WAIT_MINUTES = 10;

    /**
     * When whoever goes cannot be read, how long to wait before each new try (core#1231); from the
     * last one on, always the same. With MAX_RETRIES they add up to about a week: time to mend a
     * broken module, without trying for ever.
     *
     * @var non-empty-list<int>
     */
    public const array RETRY_MINUTES = [10, 30, 60, 120, 240, 360];

    public const int MAX_RETRIES = 32;

    /**
     * Minutes to wait before the next try, or null when there are no more.
     *
     * @param  int  $retries  how many were already made
     */
    public static function minutesToNextTry(int $retries): ?int
    {
        if ($retries >= self::MAX_RETRIES) {
            return null;
        }

        return self::RETRY_MINUTES[$retries] ?? self::RETRY_MINUTES[count(self::RETRY_MINUTES) - 1];
    }
}
