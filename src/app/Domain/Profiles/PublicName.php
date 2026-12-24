<?php

declare(strict_types=1);

namespace App\Domain\Profiles;

/**
 * The public name (`users.display_name`): how the site shows an account to other people (core#855).
 * The account name (`name`) is never published, so a public name is always chosen by the person;
 * the most the site does is suggest the first word of the account name, which never carries a
 * surname, for the person to keep, change or replace.
 */
final class PublicName
{
    /** Length of the `display_name` column */
    public const int MAX_LENGTH = 255;

    /**
     * Every character of BLANKS, for a query that has to agree with isMissing(): `trim(display_name, ?)` takes
     * them in PostgreSQL and SQLite alike, while SQL's plain trim() only takes ordinary spaces.
     */
    public const string BLANK_CHARACTERS = "\t\n\v\f\r \u{0085}\u{00A0}\u{1680}\u{180E}\u{2000}\u{2001}\u{2002}\u{2003}\u{2004}\u{2005}\u{2006}\u{2007}\u{2008}\u{2009}\u{200A}\u{2028}\u{2029}\u{202F}\u{205F}\u{3000}";

    /** Spaces of any kind (no-break and wide ones included), tabs and line breaks */
    private const string BLANKS = '[\s\p{Z}]';

    /**
     * Whether an account has no public name: none at all, or nothing but blanks.
     */
    public static function isMissing(?string $value): bool
    {
        return $value === null || preg_match('/^'.self::BLANKS.'*$/u', $value) === 1;
    }

    /**
     * How to name an account to whoever may see account names (the panel, the notices to its team, the
     * person themselves): its public name, or its account name when it has none (core#1232). Never for
     * anybody else: the site shows no name at all then.
     */
    public static function orAccountName(?string $publicName, string $accountName): string
    {
        return $publicName === null || self::isMissing($publicName) ? $accountName : $publicName;
    }

    /**
     * Only the first word of the account name, '' when it has none. Never more: further words are
     * usually surnames, and the person has not agreed to show them.
     */
    public static function suggestFrom(string $accountName): string
    {
        $words = preg_split('/'.self::BLANKS.'+/u', $accountName, -1, PREG_SPLIT_NO_EMPTY);

        if ($words === false || $words === []) {
            return '';
        }

        return mb_substr($words[0], 0, self::MAX_LENGTH);
    }
}
