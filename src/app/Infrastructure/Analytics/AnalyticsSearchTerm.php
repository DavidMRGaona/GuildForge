<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics;

use App\Infrastructure\Metrics\AnonymousQueryNormalizer;

/**
 * The search term usage analytics may carry (core#944). It is the one the searches without results
 * keep (`AnonymousQueryNormalizer`: lower case, single spaces, never with `@` or many digits, never
 * too short), cut once more to a few words' worth. On top of that rule, for analytics alone, a term
 * that looks like something other than words never goes: an address (`://`, `www.`, a domain with a
 * path), a word of 20 characters or more, a word of 8 or more that mixes letters and digits (a
 * token, a key, a code) and a long hexadecimal or base64 string. A term that does not pass is never
 * sent: the event goes out without it.
 */
final class AnalyticsSearchTerm
{
    public const int MAX_LENGTH = 50;

    private const int LONG_WORD = 20;

    private const int MIXED_WORD = 8;

    private const int HEX_WORD = 12;

    public static function from(string $query): ?string
    {
        $normalized = AnonymousQueryNormalizer::normalize($query);
        if ($normalized === null || self::looksLikeASecret($normalized)) {
            return null;
        }

        $term = trim(mb_substr($normalized, 0, self::MAX_LENGTH));

        return mb_strlen($term) < 2 ? null : $term;
    }

    /**
     * Checked on the whole normalized query, before it is cut, so what sits past the cut counts too.
     */
    private static function looksLikeASecret(string $text): bool
    {
        if (str_contains($text, '://') || str_contains($text, 'www.')) {
            return true;
        }

        foreach (explode(' ', $text) as $word) {
            $length = mb_strlen($word);

            if ($length >= self::LONG_WORD
                || preg_match('#[a-z0-9-]+(?:\.[a-z0-9-]+)+/#u', $word) === 1
                || ($length >= self::MIXED_WORD && preg_match('/\p{L}/u', $word) === 1 && preg_match('/\d/', $word) === 1)
                || ($length >= self::HEX_WORD && preg_match('/^[0-9a-f]+$/', $word) === 1)
                || ($length >= self::HEX_WORD && preg_match('#^[a-z0-9+/=_-]+$#', $word) === 1 && preg_match('#[+/=_]#', $word) === 1)
            ) {
                return true;
            }
        }

        return false;
    }
}
