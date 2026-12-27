<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Spreadsheets;

use App\Application\Spreadsheets\DTOs\SpreadsheetDTO;
use App\Application\Spreadsheets\DTOs\SpreadsheetLimitsDTO;
use App\Application\Spreadsheets\Enums\SpreadsheetFormat;
use App\Domain\Spreadsheets\Exceptions\SpreadsheetReadException;
use App\Domain\Spreadsheets\SpreadsheetReadFailure;
use App\Infrastructure\Spreadsheets\OpenSpoutSpreadsheetReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class OpenSpoutSpreadsheetReaderTest extends TestCase
{
    private const string FIXTURES = __DIR__.'/../../../Fixtures/spreadsheets/';

    private OpenSpoutSpreadsheetReader $reader;

    /** @var list<string> */
    private array $temporaryFiles = [];

    /** @var list<string> */
    private array $temporaryFolders = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->reader = new OpenSpoutSpreadsheetReader;
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            @unlink($file);
        }

        foreach ($this->temporaryFolders as $folder) {
            @rmdir($folder);
        }

        parent::tearDown();
    }

    public function test_it_reads_the_first_sheet_of_an_xlsx_with_dates_and_plain_numbers(): void
    {
        $sheet = $this->reader->read(self::FIXTURES.'members.xlsx');

        $this->assertSame(SpreadsheetFormat::Xlsx, $sheet->format);
        $this->assertSame(['Nombre', 'Email', 'Fecha de alta', 'Cuota', 'Socio número', 'Activo', 'Total'], $sheet->headers);
        $this->assertSame([2, 4], $this->rowNumbers($sheet));

        $ana = $sheet->rows[0]->values;
        $this->assertSame('Ana Pérez', $ana['Nombre']);
        $this->assertSame('ana@example.org', $ana['Email']);
        $this->assertSame('2024-03-05', $ana['Fecha de alta']);
        $this->assertSame('1234.5', $ana['Cuota']);
        $this->assertSame('17', $ana['Socio número']);
        $this->assertSame('1', $ana['Activo']);
        $this->assertSame('2469', $ana['Total'], 'A formula is read as its stored result, never as the formula');

        $luis = $sheet->rows[1]->values;
        $this->assertSame('Luis Gómez', $luis['Nombre']);
        $this->assertSame('2025-11-20 18:30:00', $luis['Fecha de alta']);
        $this->assertSame('0.1', $luis['Cuota']);
        $this->assertSame('0042', $luis['Socio número'], 'Numbers stored as text keep their leading zeros');
        $this->assertSame('0', $luis['Activo']);
        $this->assertSame('', $luis['Total'], 'A missing cell is an empty text');
    }

    public function test_it_reads_a_utf8_csv_with_bom_and_commas(): void
    {
        $sheet = $this->reader->read(self::FIXTURES.'members-utf8-bom.csv');

        $this->assertSame(SpreadsheetFormat::Csv, $sheet->format);
        $this->assertSame(['Nombre', 'Email', 'Notas'], $sheet->headers);
        $this->assertSame([2, 5, 6], $this->rowNumbers($sheet), 'Blank records are skipped but still counted');
        $this->assertSame('Llega tarde, a veces', $sheet->rows[0]->value('Notas'));
        $this->assertSame('Íñigo Núñez', $sheet->rows[1]->value('Nombre'));
        $this->assertSame("Dos\nlíneas", $sheet->rows[1]->value('Notas'));
        $this->assertSame('Zoë', $sheet->rows[2]->value('Nombre'));
        $this->assertSame('Último', $sheet->rows[2]->value('Notas'));
    }

    public function test_it_reads_a_windows_1252_csv_with_semicolons(): void
    {
        $sheet = $this->reader->read(self::FIXTURES.'members-windows-1252.csv');

        $this->assertSame(['Nombre', 'Email', 'Cuota (€)'], $sheet->headers);
        $this->assertSame('José Martínez', $sheet->rows[0]->value('Nombre'));
        $this->assertSame('25,50', $sheet->rows[0]->value('Cuota (€)'), 'CSV text is kept as written');
        $this->assertSame('María Ñúñez', $sheet->rows[1]->value('Nombre'));
    }

    public function test_it_detects_tabs_as_separator(): void
    {
        $sheet = $this->reader->read(self::FIXTURES.'members-tabs.tsv');

        $this->assertSame(['Nombre', 'Email'], $sheet->headers);
        $this->assertSame(['Nombre' => 'Ana', 'Email' => 'ana@example.org'], $sheet->rows[0]->values);
    }

    public function test_a_separator_inside_a_quoted_header_does_not_count(): void
    {
        $sheet = $this->reader->read($this->temporaryFile("\"Apellidos, nombre\";Email\n\"Pérez, Ana\";ana@example.org\n"));

        $this->assertSame(['Apellidos, nombre', 'Email'], $sheet->headers);
        $this->assertSame('Pérez, Ana', $sheet->rows[0]->value('Apellidos, nombre'));
    }

    public function test_the_content_decides_the_type_not_the_extension(): void
    {
        $sheet = $this->reader->read(self::FIXTURES.'members-xlsx-named.csv');

        $this->assertSame(SpreadsheetFormat::Xlsx, $sheet->format);
        $this->assertSame('Ana Pérez', $sheet->rows[0]->value('Nombre'));
    }

    public function test_columns_without_header_are_left_out_and_missing_cells_are_empty(): void
    {
        $sheet = $this->reader->read($this->temporaryFile("Nombre;;Email;Notas\nAna;suelto;ana@example.org\n;solo aquí;;\n"));

        $this->assertSame(['Nombre', 'Email', 'Notas'], $sheet->headers);
        $this->assertCount(1, $sheet->rows, 'A row with text only under a column without header is empty');
        $this->assertSame(['Nombre' => 'Ana', 'Email' => 'ana@example.org', 'Notas' => ''], $sheet->rows[0]->values);
    }

    public function test_it_refuses_files_that_are_not_csv_or_xlsx(): void
    {
        $this->assertFailure(SpreadsheetReadFailure::UnsupportedType, self::FIXTURES.'document.xlsx');
        $this->assertFailure(SpreadsheetReadFailure::UnsupportedType, self::FIXTURES.'legacy.xls');
        $this->assertFailure(SpreadsheetReadFailure::UnsupportedType, $this->temporaryFile("\x89PNG\r\n\x1A\n\0\0\0\rIHDR\0\0\0\x01"));
        $this->assertFailure(SpreadsheetReadFailure::UnsupportedType, $this->temporaryFile("%PDF-1.7\n\x01\x02\x03 binary"));
    }

    public function test_it_reports_broken_or_missing_files_as_unreadable(): void
    {
        $this->assertFailure(SpreadsheetReadFailure::Unreadable, self::FIXTURES.'broken.xlsx');
        $this->assertFailure(SpreadsheetReadFailure::Unreadable, self::FIXTURES.'does-not-exist.csv');
        $this->assertFailure(SpreadsheetReadFailure::Unreadable, self::FIXTURES);
    }

    public function test_it_reports_files_without_data_rows_as_empty(): void
    {
        $this->assertFailure(SpreadsheetReadFailure::Empty, self::FIXTURES.'blank.csv');
        $this->assertFailure(SpreadsheetReadFailure::Empty, self::FIXTURES.'header-only.csv');
        $this->assertFailure(SpreadsheetReadFailure::Empty, $this->temporaryFile(''));
    }

    public function test_it_refuses_repeated_headers_ignoring_case_and_accents(): void
    {
        $exception = $this->assertFailure(SpreadsheetReadFailure::DuplicateHeaders, self::FIXTURES.'duplicate-headers.xlsx');

        $this->assertSame(3, $exception->column);
        $this->assertStringNotContainsStringIgnoringCase('tel', $exception->getMessage(), 'The message never carries the file content');
    }

    public function test_it_refuses_files_over_the_byte_limit(): void
    {
        $exception = $this->assertFailure(SpreadsheetReadFailure::TooLarge, self::FIXTURES.'members-utf8-bom.csv', new SpreadsheetLimitsDTO(maxBytes: 100));

        $this->assertSame(100, $exception->limit);
    }

    public function test_it_refuses_an_xlsx_that_expands_far_beyond_the_byte_limit(): void
    {
        $path = $this->temporaryFile('');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->addFromString('xl/workbook.xml', '<workbook/>');
        $zip->addFromString('xl/worksheets/sheet1.xml', str_repeat(' ', 4 * 1024 * 1024));
        $zip->close();

        $this->assertLessThan(20_000, (int) filesize($path));
        $this->assertFailure(SpreadsheetReadFailure::TooLarge, $path, new SpreadsheetLimitsDTO(maxBytes: 20_000));
    }

    public function test_it_counts_the_bytes_really_uncompressed_not_the_declared_ones(): void
    {
        $path = $this->workbook(['xl/worksheets/sheet1.xml' => $this->sheetXml(str_repeat(' ', 4 * 1024 * 1024))]);
        $this->understateUncompressedSizes($path);

        $this->assertFailure(SpreadsheetReadFailure::TooLarge, $path, new SpreadsheetLimitsDTO(maxBytes: 20_000));
    }

    public function test_a_csv_record_with_more_fields_than_any_spreadsheet_is_refused_before_reading(): void
    {
        $this->assertFailure(SpreadsheetReadFailure::TooManyColumns, $this->temporaryFile('Nombre'.str_repeat(';', 20_000)."\nAna\n"));
    }

    public function test_an_xlsx_cell_beyond_the_last_spreadsheet_column_is_refused_before_reading(): void
    {
        $this->assertFailure(SpreadsheetReadFailure::TooManyColumns, $this->workbook([
            'xl/worksheets/sheet1.xml' => $this->sheetXml('<row r="1"><c r="A1" t="inlineStr"><is><t>Nombre</t></is></c><c r="ZZZZ1"/></row>'),
        ]));
    }

    public function test_an_xlsx_row_with_more_cells_than_any_spreadsheet_is_refused_before_reading(): void
    {
        $this->assertFailure(SpreadsheetReadFailure::TooManyColumns, $this->workbook([
            'xl/worksheets/sheet1.xml' => $this->sheetXml('<row r="1">'.str_repeat('<c/>', 16_385).'</row>'),
        ]));
    }

    /**
     * openspout fills the row up to its "spans" before reading a single cell, with or without a
     * dimension, and before 4.33.1 with no limit of its own (GHSA-84qc-g7hh-cwgg). The
     * values stay small, so that without the check these tests fail instead of ending the whole run
     * out of memory.
     */
    #[DataProvider('spansBeyondTheLastColumn')]
    public function test_row_spans_beyond_the_last_spreadsheet_column_are_refused_before_reading(string $spans, string $dimension): void
    {
        $this->assertBoundedFailure(SpreadsheetReadFailure::TooManyColumns, $this->workbook([
            'xl/worksheets/sheet1.xml' => $this->sheetXml($this->spannedRows($spans), $dimension),
        ]));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function spansBeyondTheLastColumn(): array
    {
        return [
            'without a dimension' => ['1:16385', ''],
            'with a dimension' => ['1:16385', '<dimension ref="A1:B2"/>'],
            'in scientific notation, as PHP casts it' => ['1:2e4', ''],
            'followed by another range' => ['1:16385 2:3', ''],
        ];
    }

    #[DataProvider('spansWithinTheSheet')]
    public function test_row_spans_within_the_sheet_are_read(string $spans): void
    {
        $sheet = $this->reader->read($this->workbook([
            'xl/worksheets/sheet1.xml' => $this->sheetXml($this->spannedRows($spans)),
        ]));

        $this->assertSame(['Nombre'], $sheet->headers);
        $this->assertSame('Ana', $sheet->rows[0]->value('Nombre'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function spansWithinTheSheet(): array
    {
        return [
            'one range' => ['1:5'],
            'several ranges' => ['1:3 5:9'],
            'the last column' => ['1:16384'],
            'empty' => [''],
        ];
    }

    #[DataProvider('malformedSpans')]
    public function test_malformed_row_spans_are_unreadable(string $spans): void
    {
        $this->assertFailure(SpreadsheetReadFailure::Unreadable, $this->workbook([
            'xl/worksheets/sheet1.xml' => $this->sheetXml($this->spannedRows($spans)),
        ]));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedSpans(): array
    {
        return [
            'negative' => ['1:-5'],
            'no range' => ['5'],
        ];
    }

    /**
     * openspout hands a row over at its closing tag only: rows without one are built all the same,
     * and the reader never sees them to count their cells.
     */
    #[DataProvider('rowsBuiltButNeverHandedOver')]
    public function test_rows_openspout_builds_but_never_hands_over_are_bounded(string $rows, string $dimension): void
    {
        $this->assertBoundedFailure(SpreadsheetReadFailure::TooManyRows, $this->workbook([
            'xl/worksheets/sheet1.xml' => $this->sheetXml($rows, $dimension),
        ]));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function rowsBuiltButNeverHandedOver(): array
    {
        return [
            'as wide as their spans' => [str_repeat('<row spans="1:16384"/>', 2_000), ''],
            'as wide as the dimension' => [str_repeat('<row/>', 2_000), '<dimension ref="A1:XFD9"/>'],
            'with empty spans' => [str_repeat('<row spans=""/>', 2_000), '<dimension ref="A1:XFD9"/>'],
        ];
    }

    /**
     * openspout hands over an empty row instead of one whose number does not go up: its cells would
     * be built without being counted, and its data lost without a word.
     */
    #[DataProvider('rowsOutOfOrder')]
    public function test_rows_out_of_order_or_inside_another_are_unreadable(string $rows): void
    {
        $this->assertBoundedFailure(SpreadsheetReadFailure::Unreadable, $this->workbook([
            'xl/worksheets/sheet1.xml' => $this->sheetXml($this->spannedRows('1:1').$rows),
        ]));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function rowsOutOfOrder(): array
    {
        return [
            'repeated, with wide spans' => [str_repeat('<row r="2" spans="1:16384"></row>', 1_000)],
            'repeated, with a far-away cell' => [str_repeat('<row r="2"><c r="XFD2"/></row>', 1_000)],
            'going back' => ['<row r="5"></row><row r="4"></row>'],
            'number zero' => ['<row r="0"></row>'],
            'back after a self-closed one' => ['<row r="5"/><row r="3"></row>'],
            'one inside another' => ['<row r="3"><row r="4"></row><c r="XFD3"/></row>'],
            'a self-closed one inside another' => ['<row r="3"><row r="4"/></row>'],
        ];
    }

    public function test_rows_with_gaps_and_without_numbers_are_read(): void
    {
        $sheet = $this->reader->read($this->workbook([
            'xl/worksheets/sheet1.xml' => $this->sheetXml($this->spannedRows('1:1')
                .'<row r="5"/><row><c t="inlineStr"><is><t>Eva</t></is></c></row>'
                .'<row r="9"><c r="A9" t="inlineStr"><is><t>Luz</t></is></c></row>'),
        ]));

        $this->assertSame([2, 6, 9], $this->rowNumbers($sheet));
    }

    public function test_a_dimension_beyond_the_last_spreadsheet_column_is_refused_before_reading(): void
    {
        $this->assertFailure(SpreadsheetReadFailure::TooManyColumns, $this->workbook([
            'xl/worksheets/sheet1.xml' => $this->sheetXml($this->spannedRows('1:1'), '<dimension ref="A1:XFE2"/>'),
        ]));
    }

    public function test_many_empty_rows_with_only_a_format_are_read(): void
    {
        $formatted = str_repeat('<row spans="1:50" ht="20" customHeight="1"/>', 20_000);

        $sheet = $this->reader->read($this->workbook([
            'xl/worksheets/sheet1.xml' => $this->sheetXml($this->spannedRows('1:50').$formatted, '<dimension ref="A1:AX20002"/>'),
        ]));

        $this->assertCount(1, $sheet->rows);
    }

    public function test_a_large_sheet_after_the_first_one_does_not_count(): void
    {
        $sheet = $this->reader->read($this->workbook([
            'xl/worksheets/sheet1.xml' => $this->sheetXml($this->spannedRows('1:1')),
            'xl/worksheets/sheet2.xml' => $this->sheetXml(str_repeat('<row spans="1:16384"><c><v>1</v></c></row>', 2_000), '<dimension ref="A1:XFD2000"/>'),
        ]));

        $this->assertCount(1, $sheet->rows);
    }

    public function test_it_stops_when_far_away_empty_cells_add_up_beyond_the_cell_budget(): void
    {
        $rows = '<row r="1"><c r="A1" t="inlineStr"><is><t>Nombre</t></is></c></row>';

        for ($row = 2; $row <= 400; $row++) {
            $rows .= '<row r="'.$row.'"><c r="XFD'.$row.'"/></row>';
        }

        $this->assertBoundedFailure(
            SpreadsheetReadFailure::TooManyColumns,
            $this->workbook(['xl/worksheets/sheet1.xml' => $this->sheetXml($rows)]),
            new SpreadsheetLimitsDTO(maxRows: 10),
        );
    }

    public function test_a_tag_too_long_for_a_regular_expression_hides_no_cell(): void
    {
        // A regular expression gave up on each padded tag and missed the 49 cells after it: 16 500 cells, none seen.
        $block = '<c'.str_repeat(' ', 12_000).'/>'.str_repeat('<c/>', 49);

        $this->assertFailure(SpreadsheetReadFailure::TooManyColumns, $this->workbook([
            'xl/worksheets/sheet1.xml' => $this->sheetXml('<row r="1"><c r="A1" t="inlineStr"><is><t>Nombre</t></is></c>'.str_repeat($block, 330).'</row>'),
        ]));
    }

    public function test_cell_references_written_as_character_references_are_read_as_openspout_reads_them(): void
    {
        $this->assertFailure(SpreadsheetReadFailure::TooManyColumns, $this->workbook([
            'xl/worksheets/sheet1.xml' => $this->sheetXml('<row r="1"><c r="A1" t="inlineStr"><is><t>Nombre</t></is></c><c r="&#90;&#90;&#90;&#90;1"/></row>'),
        ]));
    }

    public function test_a_broken_workbook_that_makes_openspout_fail_with_an_error_is_unreadable(): void
    {
        // Cells pointing to shared strings in a workbook without them make openspout hit an uninitialised property.
        $this->assertFailure(SpreadsheetReadFailure::Unreadable, $this->workbook([], remove: ['xl/sharedStrings.xml']));
    }

    public function test_a_formula_without_a_stored_result_arrives_as_zero(): void
    {
        $sheet = $this->reader->read($this->workbook([
            'xl/worksheets/sheet1.xml' => $this->sheetXml(
                '<row r="1"><c r="A1" t="inlineStr"><is><t>Nombre</t></is></c><c r="B1" t="inlineStr"><is><t>Total</t></is></c></row>'
                .'<row r="2"><c r="A2" t="inlineStr"><is><t>Ana</t></is></c><c r="B2"><f>1+1</f></c></row>',
            ),
        ]));

        $this->assertSame('0', $sheet->rows[0]->value('Total'));
    }

    public function test_numeric_headers_are_found_by_their_text(): void
    {
        $sheet = $this->reader->read($this->temporaryFile('2023;2024
1;2
'));

        $this->assertSame(['2023', '2024'], $sheet->headers);
        $this->assertSame('2', $sheet->rows[0]->value('2024'));
        $this->assertNull($sheet->rows[0]->value('2025'));
    }

    public function test_no_temporary_file_outlives_a_read_even_a_failed_one(): void
    {
        $root = $this->temporaryFolder();
        $reader = new OpenSpoutSpreadsheetReader(temporaryRoot: $root);
        $openSpoutFilesBefore = $this->openSpoutTemporaryFiles();

        // A large uniqueCount makes openspout cache the shared strings on disk, holding their text.
        $sharedStrings = preg_replace('/uniqueCount="\d+"/', 'uniqueCount="1000000"', $this->entryOf(self::FIXTURES.'members.xlsx', 'xl/sharedStrings.xml'));
        $reader->read($this->workbook(['xl/sharedStrings.xml' => (string) $sharedStrings]));

        // The same, with open() failing once openspout has written its cache (a workbook without sheets):
        // openspout's own close() then leaves the cache behind.
        try {
            $reader->read($this->workbook([
                'xl/sharedStrings.xml' => (string) $sharedStrings,
                'xl/workbook.xml' => '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheets/></workbook>',
            ]));
            $this->fail('A workbook without sheets cannot be opened');
        } catch (SpreadsheetReadException $exception) {
            $this->assertSame(SpreadsheetReadFailure::Unreadable, $exception->reason);
        }

        $this->assertSame([], array_values(array_diff((array) scandir($root), ['.', '..'])));
        $this->assertSame($openSpoutFilesBefore, $this->openSpoutTemporaryFiles(), 'openspout writes into the folder of the read, never the system one');
    }

    public function test_a_quote_inside_an_unquoted_csv_field_is_text_and_hides_no_separator(): void
    {
        $sheet = $this->reader->read($this->temporaryFile("Nombre;Nota\nAna;dijo \"hola\"\n\"Luis\";\"he said \"\"hi\"\"\"\n"));

        $this->assertSame('dijo "hola"', $sheet->rows[0]->value('Nota'));
        $this->assertSame('he said "hi"', $sheet->rows[1]->value('Nota'));

        $this->assertFailure(SpreadsheetReadFailure::TooManyColumns, $this->temporaryFile('Nombre;a"b'.str_repeat(';', 20_000)."\nAna\n"));
    }

    public function test_every_part_of_the_workbook_is_checked_not_only_the_usual_sheet_names(): void
    {
        $rels = $this->entryOf(self::FIXTURES.'members.xlsx', 'xl/_rels/workbook.xml.rels');

        // Without an .xml extension or the usual folder, only the relations say openspout reads it.
        $this->assertFailure(SpreadsheetReadFailure::TooManyColumns, $this->workbook([
            'xl/_rels/workbook.xml.rels' => str_replace('worksheets/sheet1.xml', 'datos/hoja.bin', $rels),
            'xl/datos/hoja.bin' => $this->sheetXml('<row r="1"><c r="A1" t="inlineStr"><is><t>Nombre</t></is></c><c r="XFE1"/></row><row r="2"><c r="A2" t="inlineStr"><is><t>Ana</t></is></c></row>'),
        ]));
    }

    public function test_sheet_targets_are_resolved_as_openspout_resolves_them(): void
    {
        $rels = $this->entryOf(self::FIXTURES.'members.xlsx', 'xl/_rels/workbook.xml.rels');
        $wide = $this->sheetXml('<row r="1"><c r="A1" t="inlineStr"><is><t>Nombre</t></is></c><c r="XFE1"/></row><row r="2"><c r="A2" t="inlineStr"><is><t>Ana</t></is></c></row>');

        // openspout takes the name literally: "../datos/hoja.bin" is the entry "xl/../datos/hoja.bin".
        foreach (['../datos/hoja.bin' => 'xl/../datos/hoja.bin', '/datos/hoja.bin' => 'xl//datos/hoja.bin', './datos/hoja.bin' => 'xl/./datos/hoja.bin'] as $target => $entry) {
            $this->assertFailure(SpreadsheetReadFailure::Unreadable, $this->workbook([
                'xl/_rels/workbook.xml.rels' => str_replace('worksheets/sheet1.xml', $target, $rels),
                $entry => $wide,
                'datos/hoja.bin' => $this->sheetXml('<row r="1"><c r="A1" t="inlineStr"><is><t>Nombre</t></is></c></row>'),
            ]));
        }

        // openspout ignores TargetMode, so a sheet marked external is still an entry it opens.
        $this->assertFailure(SpreadsheetReadFailure::Unreadable, $this->workbook([
            'xl/_rels/workbook.xml.rels' => str_replace('Target="worksheets/sheet1.xml"', 'Target="datos/hoja.bin" TargetMode="External"', $rels),
            'xl/datos/hoja.bin' => $wide,
        ]));

        // An absolute target inside xl/ is the usual entry.
        $this->assertFailure(SpreadsheetReadFailure::TooManyColumns, $this->workbook([
            'xl/_rels/workbook.xml.rels' => str_replace('worksheets/sheet1.xml', '/xl/datos/hoja.bin', $rels),
            'xl/datos/hoja.bin' => $wide,
        ]));
    }

    public function test_a_row_number_beyond_the_last_spreadsheet_row_is_refused_before_reading(): void
    {
        $this->assertFailure(SpreadsheetReadFailure::TooManyRows, $this->workbook([
            'xl/worksheets/sheet1.xml' => $this->sheetXml('<row r="1"><c r="A1" t="inlineStr"><is><t>Nombre</t></is></c></row><row r="2147483647"/>'),
        ]));
    }

    public function test_empty_rows_filled_in_by_openspout_count_against_the_budget(): void
    {
        $this->assertBoundedFailure(
            SpreadsheetReadFailure::TooManyRows,
            $this->workbook(['xl/worksheets/sheet1.xml' => $this->sheetXml(
                '<row r="1"><c r="A1" t="inlineStr"><is><t>Nombre</t></is></c></row>'
                .'<row r="1048576"><c r="A1048576" t="inlineStr"><is><t>Ana</t></is></c></row>',
            )]),
        );
    }

    public function test_parts_openspout_does_not_parse_are_not_walked_element_by_element(): void
    {
        $this->assertBoundedFailure(
            SpreadsheetReadFailure::Empty,
            $this->workbook(
                ['xl/worksheets/sheet1.xml' => $this->sheetXml('<row r="1"><c r="A1" t="inlineStr"><is><t>Nombre</t></is></c></row>')],
                files: ['customXml/item1.xml' => $this->fileOfElements(30_000_000)],
            ),
            maxSeconds: 3.0,
        );
    }

    public function test_a_sheet_with_more_elements_than_the_limits_can_need_is_refused(): void
    {
        $this->assertBoundedFailure(
            SpreadsheetReadFailure::TooLarge,
            $this->workbook(['xl/worksheets/sheet1.xml' => $this->sheetXml(str_repeat('<x/>', 200_000))]),
            new SpreadsheetLimitsDTO(maxRows: 10, maxColumns: 10),
        );
    }

    public function test_windows_1252_bytes_it_does_not_define_are_unreadable(): void
    {
        $this->assertFailure(SpreadsheetReadFailure::Unreadable, $this->temporaryFile("Nombre;Email\nJos\x81;jose@example.org\n"));
    }

    public function test_blank_csv_lines_count_against_the_budget(): void
    {
        $this->assertBoundedFailure(
            SpreadsheetReadFailure::TooManyRows,
            $this->temporaryFile('Nombre;Email
'.str_repeat("\n", 5 * 1024 * 1024 - 20).'Ana;a'),
        );
    }

    public function test_excel_csv_variants_are_read(): void
    {
        $withSeparatorLine = $this->reader->read($this->temporaryFile("sep=,\r\nNombre,Notas\r\nAna,\"a; b\"\r\n"));
        $this->assertSame(['Nombre', 'Notas'], $withSeparatorLine->headers);
        $this->assertSame(2, $withSeparatorLine->rows[0]->number, 'The sep= line is not a row, as in Excel');

        $carriageReturns = $this->reader->read($this->temporaryFile("Nombre;Email\rAna;ana@example.org\rLuis;luis@example.org\r"));
        $this->assertSame([2, 3], array_map(static fn ($row): int => $row->number, $carriageReturns->rows));

        $endOfFileMark = $this->reader->read($this->temporaryFile("Nombre;Email\r\nAna;ana@example.org\r\n\x1A"));
        $this->assertCount(1, $endOfFileMark->rows);

        $multilineHeader = $this->reader->read($this->temporaryFile("\"Nombre\ncompleto\";Email;Notas\nAna;ana@example.org;x\n"));
        $this->assertSame(["Nombre\ncompleto", 'Email', 'Notas'], $multilineHeader->headers);

        $commasInHeader = $this->reader->read($this->temporaryFile("Nombre;Dirección (calle, número, piso)\nAna;Mayor, 3, 2º\n"));
        $this->assertSame(['Nombre', 'Dirección (calle, número, piso)'], $commasInHeader->headers);
    }

    public function test_it_stops_at_the_row_limit(): void
    {
        $exception = $this->assertFailure(SpreadsheetReadFailure::TooManyRows, self::FIXTURES.'members-utf8-bom.csv', new SpreadsheetLimitsDTO(maxRows: 2));
        $this->assertSame(2, $exception->limit);

        $sheet = $this->reader->read(self::FIXTURES.'members-utf8-bom.csv', new SpreadsheetLimitsDTO(maxRows: 3));
        $this->assertCount(3, $sheet->rows);
    }

    public function test_it_refuses_headers_or_rows_wider_than_the_column_limit(): void
    {
        $exception = $this->assertFailure(SpreadsheetReadFailure::TooManyColumns, self::FIXTURES.'members.xlsx', new SpreadsheetLimitsDTO(maxColumns: 6));
        $this->assertSame(6, $exception->limit);

        $this->assertFailure(SpreadsheetReadFailure::TooManyColumns, $this->temporaryFile("a;b\n1;2;3;4\n"), new SpreadsheetLimitsDTO(maxColumns: 3));
    }

    public function test_failures_never_keep_the_underlying_exception(): void
    {
        $exception = $this->assertFailure(SpreadsheetReadFailure::Unreadable, self::FIXTURES.'broken.xlsx');

        $this->assertNull($exception->getPrevious());
    }

    /**
     * The failure must come early: these files would otherwise cost minutes.
     */
    private function assertBoundedFailure(SpreadsheetReadFailure $reason, string $path, ?SpreadsheetLimitsDTO $limits = null, float $maxSeconds = 10.0): void
    {
        $started = microtime(true);
        $this->assertFailure($reason, $path, $limits);
        $this->assertLessThan($maxSeconds, microtime(true) - $started, 'Reading must stop early');
    }

    /**
     * @return list<string>
     */
    private function openSpoutTemporaryFiles(): array
    {
        $files = glob(sys_get_temp_dir().'/{sharedstrings,xlsx}*', GLOB_BRACE);

        return $files === false ? [] : $files;
    }

    private function assertFailure(SpreadsheetReadFailure $reason, string $path, ?SpreadsheetLimitsDTO $limits = null): SpreadsheetReadException
    {
        try {
            $this->reader->read($path, $limits ?? new SpreadsheetLimitsDTO);
        } catch (SpreadsheetReadException $exception) {
            $this->assertSame($reason, $exception->reason, 'Reading '.basename($path));

            return $exception;
        }

        $this->fail('Expected '.$reason->value.' reading '.basename($path));
    }

    /**
     * @return list<int>
     */
    private function rowNumbers(SpreadsheetDTO $sheet): array
    {
        return array_map(static fn ($row): int => $row->number, $sheet->rows);
    }

    /**
     * A workbook built over a real one (members.xlsx), with the given entries replaced.
     *
     * @param  array<string, string>  $entries
     * @param  list<string>  $remove
     * @param  array<string, string>  $files  entries too large to hold as a text, by the path of their contents
     */
    private function workbook(array $entries, array $remove = [], array $files = []): string
    {
        $path = $this->temporaryFile((string) file_get_contents(self::FIXTURES.'members.xlsx'));
        $zip = new ZipArchive;
        $zip->open($path);

        foreach ($remove as $name) {
            $zip->deleteName($name);
        }

        foreach ($entries as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        foreach ($files as $name => $file) {
            $zip->addFile($file, $name);
        }

        $zip->close();

        return $path;
    }

    /**
     * An XML file with that many elements, written piece by piece: as a text, 30 million of them take
     * over 200 MB, which a process that has run many tests before may not have left.
     */
    private function fileOfElements(int $elements): string
    {
        $path = $this->temporaryFile('');
        $file = fopen($path, 'w');
        $this->assertIsResource($file);
        fwrite($file, '<?xml version="1.0"?><x>');

        for ($left = $elements; $left > 0; $left -= 100_000) {
            fwrite($file, str_repeat('<a/>', min($left, 100_000)));
        }

        fwrite($file, '</x>');
        fclose($file);

        return $path;
    }

    private function entryOf(string $path, string $name): string
    {
        $zip = new ZipArchive;
        $zip->open($path);
        $contents = (string) $zip->getFromName($name);
        $zip->close();

        return $contents;
    }

    private function spannedRows(string $spans): string
    {
        return '<row r="1" spans="'.$spans.'"><c r="A1" t="inlineStr"><is><t>Nombre</t></is></c></row>'
            .'<row r="2" spans="'.$spans.'"><c r="A2" t="inlineStr"><is><t>Ana</t></is></c></row>';
    }

    private function sheetXml(string $rows, string $beforeRows = ''): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.$beforeRows.'<sheetData>'
            .$rows.'</sheetData></worksheet>';
    }

    /**
     * Rewrites every uncompressed size in the archive's headers to 1 byte, as a crafted ZIP bomb would.
     */
    private function understateUncompressedSizes(string $path): void
    {
        $bytes = (string) file_get_contents($path);

        foreach (["PK\x03\x04" => 22, "PK\x01\x02" => 24] as $signature => $offset) {
            $position = 0;

            while (($position = strpos($bytes, $signature, $position)) !== false) {
                $bytes = substr_replace($bytes, pack('V', 1), $position + $offset, 4);
                $position += 4;
            }
        }

        file_put_contents($path, $bytes);
    }

    private function temporaryFolder(): string
    {
        $path = $this->temporaryFile('');
        unlink($path);
        mkdir($path);
        $this->temporaryFolders[] = $path;

        return $path;
    }

    private function temporaryFile(string $contents): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'gf-sheet-test-');
        file_put_contents($path, $contents);
        $this->temporaryFiles[] = $path;

        return $path;
    }
}
