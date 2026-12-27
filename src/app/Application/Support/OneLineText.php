<?php

declare(strict_types=1);

namespace App\Application\Support;

/**
 * @internal A short text another module gives, as the DTOs of the contracts keep it: one line of
 * plain text, without control or format characters, cut to a maximum. Text that is not valid UTF-8,
 * or in which nothing can be seen, comes out empty.
 */
final class OneLineText
{
    public static function of(string $text, int $maxLength): string
    {
        $oneLine = trim((string) preg_replace(['/\s+/u', '/[\p{Cc}\p{Cf}]/u'], [' ', ''], $text));
        $oneLine = trim((string) preg_replace('/ {2,}/', ' ', $oneLine));

        return mb_strlen($oneLine) > $maxLength
            ? rtrim(mb_substr($oneLine, 0, $maxLength - 1)).'…'
            : $oneLine;
    }
}
