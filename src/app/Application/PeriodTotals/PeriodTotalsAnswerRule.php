<?php

declare(strict_types=1);

namespace App\Application\PeriodTotals;

use App\Application\PeriodTotals\DTOs\PeriodTotalDTO;

/** @internal What the totals a source answers must keep as a whole (core#1333), for the reader and the double of its consumers */
final class PeriodTotalsAnswerRule
{
    /**
     * Why the answer is refused, or null when it is right. Read as mixed: a module may answer
     * anything, whatever its PHPDoc says.
     */
    public static function problemOf(mixed $totals): ?string
    {
        if (! is_array($totals) || ! array_is_list($totals) || ! array_all($totals, static fn (mixed $total): bool => $total instanceof PeriodTotalDTO)) {
            return 'broke_contract';
        }

        // Nothing there was is a 0 with its name; nothing said would leave a hole nobody sees
        if ($totals === []) {
            return 'no_totals';
        }

        return count(array_unique(array_column($totals, 'key'))) === count($totals) ? null : 'repeated_key';
    }
}
