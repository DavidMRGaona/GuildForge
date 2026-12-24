<?php

declare(strict_types=1);

namespace App\Domain\Legal\Text;

/**
 * Joins the phrases modules put in a slot of the privacy policy (core#1278): «a», «a y b», «a, b y c».
 * The core's way, so every module reads the same whatever the combination. `or` joins alternatives.
 */
final class PolicyEnumeration
{
    /**
     * @param  list<string>  $items  already in the order they are read
     */
    public static function join(array $items, string $locale = 'es', bool $alternatives = false): string
    {
        $word = match ($locale) {
            'en' => $alternatives ? 'or' : 'and',
            default => $alternatives ? 'o' : 'y',
        };

        return match (count($items)) {
            0 => '',
            1 => $items[0],
            default => implode(', ', array_slice($items, 0, -1)).' '.$word.' '.$items[count($items) - 1],
        };
    }
}
