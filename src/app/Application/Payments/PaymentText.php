<?php

declare(strict_types=1);

namespace App\Application\Payments;

/**
 * @internal The texts of the payment DTOs (core#1024): one line of plain text, without control or
 * format characters, cut to a maximum. Text that is not valid UTF-8 comes out empty.
 */
final class PaymentText
{
    public static function oneLine(string $text, int $maxLength): string
    {
        $oneLine = trim((string) preg_replace(['/\s+/u', '/[\p{Cc}\p{Cf}]/u'], [' ', ''], $text));
        $oneLine = trim((string) preg_replace('/ {2,}/', ' ', $oneLine));

        return mb_strlen($oneLine) > $maxLength
            ? rtrim(mb_substr($oneLine, 0, $maxLength - 1)).'…'
            : $oneLine;
    }

    public static function holdsEmail(string $text): bool
    {
        return preg_match('/[^\s@]+@[^\s@]+\.[^\s@]+/u', $text) === 1;
    }
}
