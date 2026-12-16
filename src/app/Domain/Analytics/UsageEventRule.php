<?php

declare(strict_types=1);

namespace App\Domain\Analytics;

/**
 * The rules every usage event follows (core#943), on the server and in the browser: names of
 * `<module>.<thing>.<verb>`, flat properties of declared keys, counts in buckets, short values.
 */
final class UsageEventRule
{
    /** Umami keeps at most 50 characters of an event name */
    public const int MAX_NAME_LENGTH = 50;

    /** Longest value of a `text`, `key` or `choice` property */
    public const int MAX_VALUE_LENGTH = 50;

    /** Most properties an event declares (the automatic ones aside) */
    public const int MAX_PROPERTIES = 10;

    /** Most values a `choice` property declares */
    public const int MAX_CHOICES = 50;

    /** Owner of the core's own events */
    public const string CORE_OWNER = 'core';

    /** Owner of the panel's automatic events: nobody declares them */
    public const string PANEL_OWNER = 'panel';

    /** Added to every event by the core; no event declares them */
    public const array AUTOMATIC_PROPERTIES = ['module', 'audience', 'origin', 'page'];

    /** The buckets a count is sent as, from the lowest */
    public const array BUCKETS = ['0', '1', '2-5', '6-20', '21+'];

    private const string WORD = '[a-z0-9]+(?:[_-][a-z0-9]+)*';

    private const string PROPERTY_KEY = '/^[a-z][a-z0-9_]{0,39}$/D';

    public static function isPropertyKey(string $key): bool
    {
        return preg_match(self::PROPERTY_KEY, $key) === 1;
    }

    /**
     * A code word of `[a-z0-9]` parts joined by `-` or `_`: what `choice` and `key` values are.
     */
    public static function isWord(string $value): bool
    {
        return strlen($value) <= self::MAX_VALUE_LENGTH && preg_match('/^'.self::WORD.'$/D', $value) === 1;
    }

    /**
     * The bucket of a count; null for a negative one.
     */
    public static function bucketOf(int $count): ?string
    {
        return match (true) {
            $count < 0 => null,
            $count <= 1 => (string) $count,
            $count <= 5 => '2-5',
            $count <= 20 => '6-20',
            default => '21+',
        };
    }

    /**
     * A short text as it may leave: control, bidi and format characters dropped, blanks collapsed,
     * cut to its length in characters. Empty when nothing is left.
     */
    public static function shortText(string $value, int $maxLength = self::MAX_VALUE_LENGTH): string
    {
        if (! mb_check_encoding($value, 'UTF-8')) {
            return '';
        }

        $clean = (string) preg_replace('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]+/u', ' ', $value);
        $clean = trim((string) preg_replace('/\s+/u', ' ', $clean));

        return mb_substr($clean, 0, max(0, min($maxLength, self::MAX_VALUE_LENGTH)));
    }

    /**
     * @internal the pattern of one part of a name
     */
    public static function wordPattern(): string
    {
        return self::WORD;
    }
}
