<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Spreadsheets;

use App\Application\Spreadsheets\DTOs\SpreadsheetCellsDTO;
use App\Application\Spreadsheets\DTOs\SpreadsheetLimitsDTO;
use App\Application\Spreadsheets\Enums\SpreadsheetFormat;
use App\Domain\Spreadsheets\Exceptions\SpreadsheetReadException;
use App\Domain\Spreadsheets\SpreadsheetReadFailure;
use App\Infrastructure\Spreadsheets\OpenSpoutSpreadsheetReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SpreadsheetRowsTest extends TestCase
{
    private const string FIXTURES = __DIR__.'/../../../Fixtures/spreadsheets/';

    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function test_what_comes_before_a_table_hides_none_of_its_columns(): void
    {
        $rows = $this->rows("Movimientos de la cuenta\r\n\r\nTitular;Asociación de ejemplo\r\nFecha;Concepto;Importe;Importe\r\n01/03/2027;Cuota, marzo;30,00;1.230,00\r\n");

        $this->assertSame(SpreadsheetFormat::Csv, $rows->format);
        $this->assertSame([
            1 => ['Movimientos de la cuenta'],
            3 => ['Titular', 'Asociación de ejemplo'],
            4 => ['Fecha', 'Concepto', 'Importe', 'Importe'],
            5 => ['01/03/2027', 'Cuota, marzo', '30,00', '1.230,00'],
        ], $this->byNumber($rows));
    }

    public function test_cells_keep_their_place_and_blank_ones_at_the_end_go(): void
    {
        $this->assertSame([1 => ['', 'b', '', 'd'], 2 => ['a']], $this->byNumber($this->rows(";b;;d;;\na;;;;;\n;;;;;\n")));
    }

    public function test_an_xlsx_gives_the_same_texts_as_with_a_header(): void
    {
        $rows = (new OpenSpoutSpreadsheetReader)->rows(self::FIXTURES.'members.xlsx');

        $this->assertSame(SpreadsheetFormat::Xlsx, $rows->format);
        $byNumber = $this->byNumber($rows);
        $this->assertSame([1, 2, 4], array_keys($byNumber));
        $this->assertSame('Nombre', $byNumber[1][0]);
        $this->assertSame(['2024-03-05', '1234.5', '17', '1', '2469'], array_slice($byNumber[2], 2, 5));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function separators(): iterable
    {
        yield 'tabs, with commas in every amount' => ["Extracto\nFecha\tConcepto\tImporte\tSaldo\n01/03\tCuota\t30,00\t130,00\n02/03\tLuz\t-20,50\t109,50\n", ['02/03', 'Luz', '-20,50', '109,50']];
        yield 'semicolons, with commas before and in the table' => ["Cuenta: Banco, principal\nFecha;Concepto;Importe\n01/03;Cuota;30,00\n02/03;Luz;-20,50\n", ['02/03', 'Luz', '-20,50']];
        yield 'commas, with a semicolon in a text' => ["Extracto\nFecha,Concepto,Importe\n01/03,Cuota; marzo,\"30,00\"\n02/03,Luz,\"-20,50\"\n", ['02/03', 'Luz', '-20,50']];
        yield 'the one Excel names' => ["sep=;\nExtracto\n02/03;Luz;-20,50\n", ['02/03', 'Luz', '-20,50']];
        yield 'a single column' => ["Extracto\nLuz\n", ['Luz']];
    }

    /**
     * @param  list<string>  $last
     */
    #[DataProvider('separators')]
    public function test_the_separator_is_the_one_most_rows_agree_on(string $csv, array $last): void
    {
        $byNumber = $this->byNumber($this->rows($csv));

        $this->assertSame($last, end($byNumber));
    }

    public function test_the_table_may_start_after_many_rows(): void
    {
        $csv = str_repeat("Aviso, con coma\n", 12)."Fecha;Concepto;Importe\n".str_repeat("01/03;Cuota;30\n", 20);

        $this->assertSame(['01/03', 'Cuota', '30'], $this->byNumber($this->rows($csv))[33]);
    }

    public function test_it_keeps_to_the_limits(): void
    {
        $this->assertFailure(SpreadsheetReadFailure::TooManyRows, "a\nb\nc\n", new SpreadsheetLimitsDTO(maxRows: 2));
        $this->assertFailure(SpreadsheetReadFailure::TooManyColumns, "a;b;c\n1;2;3\n", new SpreadsheetLimitsDTO(maxColumns: 2));
        $this->assertFailure(SpreadsheetReadFailure::TooLarge, str_repeat('a', 20), new SpreadsheetLimitsDTO(maxBytes: 10));
        $this->assertCount(2, $this->rows("a\n\nb\n", new SpreadsheetLimitsDTO(maxRows: 2))->rows);
    }

    public function test_what_is_no_sheet_is_refused_as_with_a_header(): void
    {
        $this->assertFailure(SpreadsheetReadFailure::Empty, " \n\n\t\n");
        $this->assertFailure(SpreadsheetReadFailure::UnsupportedType, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".'old');
    }

    private function rows(string $csv, SpreadsheetLimitsDTO $limits = new SpreadsheetLimitsDTO): SpreadsheetCellsDTO
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'gf-rows-test-');
        file_put_contents($path, $csv);
        $this->temporaryFiles[] = $path;

        return (new OpenSpoutSpreadsheetReader)->rows($path, $limits);
    }

    private function assertFailure(SpreadsheetReadFailure $reason, string $csv, SpreadsheetLimitsDTO $limits = new SpreadsheetLimitsDTO): void
    {
        try {
            $this->rows($csv, $limits);
        } catch (SpreadsheetReadException $exception) {
            $this->assertSame($reason, $exception->reason);

            return;
        }

        $this->fail('Expected '.$reason->value);
    }

    /**
     * @return array<int, list<string>>
     */
    private function byNumber(SpreadsheetCellsDTO $rows): array
    {
        $byNumber = [];

        foreach ($rows->rows as $row) {
            $byNumber[$row->number] = $row->cells;
        }

        return $byNumber;
    }
}
