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

    /** A closed key such as a filter or its value (core#944) or a panel resource: `set` and `none` included */
    private const string KEY = '/^[a-z0-9][a-z0-9_.:-]{0,49}$/D';

    /** Digits in a text past which it may be a phone, an id or a date of birth */
    private const int MAX_TEXT_DIGITS = 6;

    /** A word this long may be a token or an address */
    private const int MAX_TEXT_WORD = 19;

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
     * A value of a `choice` property: a code word, or a range such as `2-5` or `21+`.
     */
    public static function isChoice(string $value): bool
    {
        return strlen($value) <= self::MAX_VALUE_LENGTH && preg_match('/^'.self::WORD.'\+?$/D', $value) === 1;
    }

    /**
     * A closed key: `[a-z0-9]` first, then `[a-z0-9_.:-]`, 50 at most.
     */
    public static function isKey(string $value): bool
    {
        return preg_match(self::KEY, $value) === 1;
    }

    /**
     * Whether a short text may leave at all: never one with `@`, `://`, seven digits or more, or a
     * word of 20 characters or more (an email, an address, a phone, a token).
     */
    public static function isSafeText(string $value): bool
    {
        if (str_contains($value, '@') || str_contains($value, '://') || preg_match_all('/\d/u', $value) > self::MAX_TEXT_DIGITS) {
            return false;
        }

        return array_all(preg_split('/\s+/u', $value) ?: [], fn ($word) => mb_strlen($word) <= self::MAX_TEXT_WORD);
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
