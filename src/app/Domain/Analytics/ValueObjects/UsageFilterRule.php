<?php

declare(strict_types=1);

namespace App\Domain\Analytics\ValueObjects;

/**
 * What a declared filter may name in usage analytics (core#944): the key, the page and each allowed
 * value are short plain words, never text somebody wrote, and two words are reserved for the
 * browser's own answers (`set` for a value the list does not hold, `none` for a filter cleared).
 */
final class UsageFilterRule
{
    /** What the browser sends for a value that is open or not in the declared list */
    public const string SET = 'set';

    /** What the browser sends when a filter is cleared */
    public const string NONE = 'none';

    /** A closed list keeps at most this many values: more is data, not a list to dash on */
    public const int MAX_VALUES = 200;

    private const string KEY = '/^[a-z][a-z0-9_]{0,39}$/D';

    private const string PAGE = '/^[A-Za-z0-9][A-Za-z0-9_.:\/-]{0,119}$/D';

    private const string VALUE = '/^[a-z0-9][a-z0-9_.:-]{0,49}$/D';

    public static function isKey(string $key): bool
    {
        return preg_match(self::KEY, $key) === 1;
    }

    public static function isPage(string $page): bool
    {
        return preg_match(self::PAGE, $page) === 1;
    }

    public static function isValue(string $value): bool
    {
        return preg_match(self::VALUE, $value) === 1 && $value !== self::SET && $value !== self::NONE;
    }

    /**
     * The values of a list that may travel: valid, without repeats and no more than MAX_VALUES.
     *
     * @param  array<mixed>  $values
     * @return list<string>
     */
    public static function cleanValues(array $values): array
    {
        $clean = [];
        foreach ($values as $value) {
            if (is_string($value) && self::isValue($value)) {
                $clean[$value] = true;
            }

            if (count($clean) >= self::MAX_VALUES) {
                break;
            }
        }

        return array_map(strval(...), array_keys($clean));
    }
}
