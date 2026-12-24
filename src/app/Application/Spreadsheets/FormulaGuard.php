<?php

declare(strict_types=1);

namespace App\Application\Spreadsheets;

use RuntimeException;

/**
 * Keeps a text written by people from being run as a formula by a spreadsheet (CSV injection), with
 * a single quote before what would start one. Only for texts: an amount below zero is a number, and
 * whoever writes the file leaves it as it is.
 */
final class FormulaGuard
{
    /** Where a cell may start, the spaces and quotes some programs skip there, and what could make a formula of it. */
    private const string CELL_START = '/(?:^|[,;\t\r\n])([ "\']*+)([=+\-@])/';

    /** A text in a cell of its own, as in a workbook. */
    public static function neutralise(string $text): string
    {
        return preg_match('/^[=+\-@\t\r]/', $text) === 1 ? "'".$text : $text;
    }

    /**
     * A text in a CSV. Whoever opens the file may split it by another separator than the one it was
     * written with, so what follows a comma, a semicolon, a tab or a line break inside the text is
     * guarded as the start of a cell. After a space, a sign with no call behind it is an amount or a
     * dash («Luz, -5 €») and stays as it is.
     */
    public static function neutraliseInCsv(string $text): string
    {
        // Found once for the whole text: looking ahead from each sign would take the square of its length.
        $lastCall = strlen($text) - strcspn(strrev($text), '(|!=') - 1;

        $guarded = preg_replace_callback(
            self::CELL_START,
            static function (array $match) use ($lastCall): string {
                [$sign, $position] = $match[2];
                $runs = ! str_contains($match[1][0], ' ') || $sign === '=' || $sign === '@' || $position < $lastCall;

                return $runs ? substr($match[0][0], 0, -1)."'".$sign : $match[0][0];
            },
            $text,
            flags: PREG_OFFSET_CAPTURE,
        ) ?? throw new RuntimeException('A text could not be guarded against formulas');

        return preg_match('/^[\t\r]/', $guarded) === 1 ? "'".$guarded : $guarded;
    }
}
