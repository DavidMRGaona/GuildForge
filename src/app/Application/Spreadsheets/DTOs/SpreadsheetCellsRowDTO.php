<?php

declare(strict_types=1);

namespace App\Application\Spreadsheets\DTOs;

final readonly class SpreadsheetCellsRowDTO
{
    /**
     * @param  int  $number  The row number as a spreadsheet program shows it (1 is the first row of the file)
     * @param  non-empty-list<string>  $cells  Text of each cell from the first column, '' for an empty one, up to the last with text
     */
    public function __construct(
        public int $number,
        public array $cells,
    ) {}

    /**
     * The text of a column, 0 being the first; '' past the last one with text.
     */
    public function cell(int $column): string
    {
        return $this->cells[$column] ?? '';
    }
}
