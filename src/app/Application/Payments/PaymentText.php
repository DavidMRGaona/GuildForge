<?php

declare(strict_types=1);

namespace App\Application\Payments;

/**
 * @internal What the texts of the payment DTOs must not hold (core#1024); they are kept as OneLineText says.
 */
final class PaymentText
{
    public static function holdsEmail(string $text): bool
    {
        return preg_match('/[^\s@]+@[^\s@]+\.[^\s@]+/u', $text) === 1;
    }
}
