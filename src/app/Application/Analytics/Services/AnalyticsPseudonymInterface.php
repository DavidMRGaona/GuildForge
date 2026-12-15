<?php

declare(strict_types=1);

namespace App\Application\Analytics\Services;

use DateTimeInterface;

/**
 * The daily pseudonym that links what one browser does on one day (core#942): a keyed hash of a
 * random seed kept in the session and the day in the display zone. Another day, another session
 * or another installation give another one; it is never stored anywhere.
 */
interface AnalyticsPseudonymInterface
{
    /** Its length: Umami keeps at most 50 characters of a distinct id */
    public const int LENGTH = 32;

    /**
     * A new random seed for a session.
     */
    public function newSeed(): string;

    /**
     * The pseudonym of a seed on a day (only its date counts).
     */
    public function of(string $seed, DateTimeInterface $day): string;
}
