<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics;

use App\Infrastructure\Metrics\AnonymousQueryNormalizer;

/**
 * The search term usage analytics may carry (core#944). It is the one the searches without results
 * keep (`AnonymousQueryNormalizer`: lower case, single spaces, never with `@` or many digits, never
 * too short), cut once more to a few words' worth. A term that does not pass is never sent: the
 * event goes out without it.
 */
final class AnalyticsSearchTerm
{
    public const int MAX_LENGTH = 50;

    public static function from(string $query): ?string
    {
        $normalized = AnonymousQueryNormalizer::normalize($query);
        if ($normalized === null) {
            return null;
        }

        $term = trim(mb_substr($normalized, 0, self::MAX_LENGTH));

        return mb_strlen($term) < 2 ? null : $term;
    }
}
