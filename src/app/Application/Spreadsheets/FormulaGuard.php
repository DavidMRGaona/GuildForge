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
    /** Where a cell may start, with the spaces and quotes some programs skip there, before what a formula starts with. */
    private const string CELL_START = '/(?:^|[,;\t\r\n])[ "\']*+(?=[=+\-@])/';

    /** A text in a cell of its own, as in a workbook. */
    public static function neutralise(string $text): string
    {
        return preg_match('/^[=+\-@\t\r]/', $text) === 1 ? "'".$text : $text;
    }

    /**
     * A text in a CSV. Whoever opens the file may split it by another separator than the one it was
     * written with, so what follows a comma, a semicolon, a tab or a line break inside the text is
     * guarded as the start of a cell. A sign is guarded whatever comes behind it, an amount too: split
     * that way, the next column goes on with the same cell and may make a formula of it.
     */
    public static function neutraliseInCsv(string $text): string
    {
        $guarded = preg_replace(self::CELL_START, "$0'", $text)
            ?? throw new RuntimeException('A text could not be guarded against formulas');

        return preg_match('/^[\t\r]/', $guarded) === 1 ? "'".$guarded : $guarded;
    }
}
