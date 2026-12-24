<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

/**
 * What PostgreSQL says about a query that failed, without the values of the query (core#1291). Its first
 * line names constraints, columns and types; the ones after it (DETAIL, CONTEXT) repeat the row or the key.
 */
final class PostgresErrorText
{
    /** No value in these, and Laravel tells a lost connection by words that may be in any line */
    private const string ABOUT_THE_CONNECTION = '/\A(?:HY|08|57P)/';

    /** Data exceptions: the only ones that quote the value in the first line, where others quote names */
    private const string ABOUT_A_VALUE = '22';

    /** Up to the end, since the value may hold quotes too, but for the one sentence that goes on after it */
    private const string QUOTED_VALUE = '/(?:"|«|„).*?(?= is out of range for type [\w ]+\z|\z)/s';

    public static function withoutValues(string $text, string $sqlState): string
    {
        if (preg_match(self::ABOUT_THE_CONNECTION, $sqlState) === 1) {
            return $text;
        }

        $firstLine = rtrim(explode("\n", $text, 2)[0]);

        return str_starts_with($sqlState, self::ABOUT_A_VALUE)
            ? (string) preg_replace(self::QUOTED_VALUE, '…', $firstLine, 1)
            : $firstLine;
    }
}
