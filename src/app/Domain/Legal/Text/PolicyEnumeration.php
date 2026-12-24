<?php

declare(strict_types=1);

namespace App\Domain\Legal\Text;

/**
 * Joins the phrases modules put in a slot of the privacy policy (core#1278): «a», «a y b», «a, b y c».
 * A phrase said twice by two modules is said once. In Spanish the word before the last phrase follows
 * the sound: «y» becomes «e» before «i» or «hi» that is a vowel («encuestas e inscripciones»), and «o»
 * becomes «u» before «o» or «ho» («mesas u hogares»). `$alternatives` joins with «o».
 */
final class PolicyEnumeration
{
    /**
     * @param  list<string>  $items  already in the order they are read
     */
    public static function join(array $items, string $locale = 'es', bool $alternatives = false): string
    {
        $items = array_values(array_unique($items));

        return match (count($items)) {
            0 => '',
            1 => $items[0],
            default => implode(', ', array_slice($items, 0, -1)).' '.self::word($items[count($items) - 1], $locale, $alternatives).' '.$items[count($items) - 1],
        };
    }

    private static function word(string $next, string $locale, bool $alternatives): string
    {
        if (str_starts_with(strtolower($locale), 'en')) {
            return $alternatives ? 'or' : 'and';
        }

        // What is read first, without quotes, brackets or opening marks
        $start = mb_strtolower((string) preg_replace('/^[^\p{L}\p{N}]+/u', '', $next));

        if ($alternatives) {
            return preg_match('/^h?[oóô]/u', $start) === 1 ? 'u' : 'o';
        }

        // «índices» and «historiales» take «e». «hielo», «hierba» and «iones» keep «y»: the i is a glide there
        return preg_match('/^(?:h?í|h?i(?![aeiouáéíóú]))/u', $start) === 1 ? 'e' : 'y';
    }
}
