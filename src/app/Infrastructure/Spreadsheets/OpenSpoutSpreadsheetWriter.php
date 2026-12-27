<?php

declare(strict_types=1);

namespace App\Infrastructure\Spreadsheets;

use App\Application\Spreadsheets\DTOs\SpreadsheetTemplateDTO;
use App\Application\Spreadsheets\Services\SpreadsheetWriterInterface;
use App\Domain\Spreadsheets\Exceptions\SpreadsheetWriteException;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Properties;
use OpenSpout\Writer\XLSX\Writer;
use Throwable;

/**
 * SpreadsheetWriterInterface over openspout. Texts are always string cells: openspout's
 * Cell::fromValue() would turn a text starting with «=» into a formula. U+FFFE and U+FFFF, which XML
 * cannot hold, are left out of every text (core#1329): openspout would write them as `_xFFFF_`.
 */
final readonly class OpenSpoutSpreadsheetWriter implements SpreadsheetWriterInterface
{
    /**
     * @param  string|null  $temporaryRoot  Where each call's temporary folder goes; the system's by default
     */
    public function __construct(
        private ?string $temporaryRoot = null,
    ) {}

    private const array NOT_IN_XML = ["\u{FFFE}", "\u{FFFF}"];

    private const int MIN_COLUMN_WIDTH = 10;

    private const int MAX_COLUMN_WIDTH = 60;

    /** Room for the bold header and the filter arrow some programs add. */
    private const int COLUMN_PADDING = 3;

    public function write(SpreadsheetTemplateDTO $template): string
    {
        $folder = null;

        try {
            // openspout writes the workbook's parts in its temporary folder before zipping them.
            $folder = TemporaryFolder::create($this->temporaryRoot);
            $path = $folder->path.DIRECTORY_SEPARATOR.'template.xlsx';
            $this->writeTo($path, $folder->path, $template);
            $bytes = file_get_contents($path);
        } catch (Throwable) {
            throw SpreadsheetWriteException::failed();
        } finally {
            $folder?->delete();
        }

        if ($bytes === false || $bytes === '') {
            throw SpreadsheetWriteException::failed();
        }

        return $bytes;
    }

    private function writeTo(string $path, string $temporaryFolder, SpreadsheetTemplateDTO $template): void
    {
        // Before the widths are worked out, so they fit what is written
        $headers = array_map($this->clean(...), $template->headers);
        $rows = array_map(
            fn (array $values): array => array_map(fn (string|int|float|null $value): string|int|float|null => is_string($value) ? $this->clean($value) : $value, $values),
            $template->rows,
        );

        $options = new Options;
        $options->setTempFolder($temporaryFolder);
        $options->setProperties($this->properties($template));
        $writer = new Writer($options);
        $writer->openToFile($path);

        $sheet = $writer->getCurrentSheet();
        $sheet->setName($this->sheetName($template->sheetName));
        // Rows above the second one stay in view while scrolling.
        $sheet->setSheetView((new SheetView)->setFreezeRow(2));

        // Widths must be set before the first row is written.
        foreach ($this->columnWidths($headers, $rows) as $column => $width) {
            $sheet->setColumnWidth($width, $column);
        }

        $writer->addRow(new Row(
            array_map(static fn (string $header): Cell => new StringCell($header, null), $headers),
            (new Style)->setFontBold(),
        ));

        foreach ($rows as $values) {
            $writer->addRow(new Row(array_map($this->cell(...), $values)));
        }

        $writer->close();
    }

    /**
     * Every property openspout would fill in with its own name is given here, empty when the template
     * says nothing (core#1330).
     */
    private function properties(SpreadsheetTemplateDTO $template): Properties
    {
        return new Properties(
            title: $this->property($template->title),
            application: null,
            creator: $this->property($template->author),
            lastModifiedBy: null,
        );
    }

    /**
     * openspout puts the properties in their XML as they come. They are escaped as plain XML, not as
     * openspout does with cells, whose `_x0041_` means nothing in a property.
     */
    private function property(?string $text): ?string
    {
        return $text === null ? null : htmlspecialchars($this->clean($text), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private function clean(string $text): string
    {
        return str_replace(self::NOT_IN_XML, '', $text);
    }

    /**
     * The template's name is valid, but what is left of it once cleaned may be empty or have a quote
     * at an end, which no sheet name can.
     */
    private function sheetName(string $name): string
    {
        $clean = trim($this->clean($name), "'");

        return $clean === '' ? SpreadsheetTemplateDTO::DEFAULT_SHEET_NAME : $clean;
    }

    private function cell(string|int|float|null $value): Cell
    {
        return match (true) {
            $value === null => new EmptyCell(null, null),
            is_string($value) => new StringCell($value, null),
            default => new NumericCell($value, null),
        };
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string|int|float|null>>  $rows
     * @return array<int<1, max>, float> Width in characters keyed by 1-based column
     */
    private function columnWidths(array $headers, array $rows): array
    {
        $widths = [];

        foreach ($headers as $index => $header) {
            $longest = mb_strlen($header);

            foreach ($rows as $values) {
                $longest = max($longest, mb_strlen((string) ($values[$index] ?? '')));
            }

            $widths[$index + 1] = (float) max(self::MIN_COLUMN_WIDTH, min(self::MAX_COLUMN_WIDTH, $longest + self::COLUMN_PADDING));
        }

        return $widths;
    }
}
