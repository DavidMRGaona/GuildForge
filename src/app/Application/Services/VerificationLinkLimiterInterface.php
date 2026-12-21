<?php

declare(strict_types=1);

namespace App\Application\Services;

/**
 * How many email verification links an account may get (core#1032): one a minute, five an hour and
 * ten a day. The link sent on registering counts as the first. Every method throws when the store
 * behind the counters cannot answer; callers decide how to fail (the resend refuses to send).
 */
interface VerificationLinkLimiterInterface
{
    public const int PER_MINUTE = 1;

    public const int PER_HOUR = 5;

    public const int PER_DAY = 10;

    /**
     * Seconds until the account may ask for another link: 0 when it may now.
     */
    public function secondsUntilAvailable(string $userId): int;

    /**
     * Takes one link from the account's allowance before sending it: 0 when taken, otherwise the
     * seconds to wait, and the link must not be sent. Two requests at once never both get one.
     */
    public function take(string $userId): int;

    /**
     * Counts a link sent without asking (on registering), whatever the allowance left.
     */
    public function record(string $userId): void;
}
