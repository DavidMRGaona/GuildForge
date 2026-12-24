<?php

declare(strict_types=1);

namespace App\Application\Spreadsheets\Services;

use App\Application\Spreadsheets\DTOs\SpreadsheetCellsDTO;
use App\Application\Spreadsheets\DTOs\SpreadsheetLimitsDTO;
use App\Domain\Spreadsheets\Exceptions\SpreadsheetReadException;

/**
 * As SpreadsheetReaderInterface, for files whose table does not start on the first row (a bank
 * statement, with the holder and the account above it): every row with text, by position, and the
 * module says which one is the header. The same types, texts, limits and failures, but for
 * `duplicate_headers`, which never happens.
 * Docs: docs/modules/spreadsheets.md.
 */
interface SpreadsheetRowReaderInterface
{
    /**
     * @param  string  $path  A local file, e.g. an UploadedFile's getRealPath()
     * @param  SpreadsheetLimitsDTO  $limits  `maxRows` counts every row with text
     *
     * @throws SpreadsheetReadException with a closed reason; it never carries the file's content, and
     *                                  userMessage() is what to tell the person
     */
    public function rows(string $path, SpreadsheetLimitsDTO $limits = new SpreadsheetLimitsDTO): SpreadsheetCellsDTO;
}
