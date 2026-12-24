<?php

declare(strict_types=1);

namespace App\Application\Spreadsheets\DTOs;

use App\Application\Spreadsheets\Enums\SpreadsheetFormat;

/**
 * The first sheet of a file as it is, without saying which row is the header.
 */
final readonly class SpreadsheetCellsDTO
{
    /**
     * @param  non-empty-list<SpreadsheetCellsRowDTO>  $rows  Rows with text, blank ones skipped
     */
    public function __construct(
        public SpreadsheetFormat $format,
        public array $rows,
    ) {}
}
