<?php

declare(strict_types=1);

namespace App\Application\Payments;

use DateTimeImmutable;

/**
 * A calendar day in the display zone, written `YYYY-MM-DD` (core#1024): never an instant, so storing or
 * comparing it never moves it to another day. Two of them compare as text.
 */
final class PaymentDay
{
    public static function isValid(string $day): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) !== 1) {
            return false;
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        // 30 February parses as 2 March
        return $parsed !== false && $parsed->format('Y-m-d') === $day;
    }
}
