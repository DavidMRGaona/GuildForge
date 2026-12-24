<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Spreadsheets;

use App\Application\Spreadsheets\FormulaGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Names, answers and concepts are written by people: no spreadsheet may run one as a formula,
 * however it splits the file.
 */
final class FormulaGuardTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function formulas(): array
    {
        return [
            'equals' => ['=HYPERLINK("http://example.test","Clic")'],
            'plus' => ['+34 600 000 000'],
            'minus' => ['-2+3'],
            'at' => ['@SUM(A1:A3)'],
            'tab' => ["\tx"],
            'carriage return' => ["\rx"],
        ];
    }

    #[DataProvider('formulas')]
    public function test_a_text_that_starts_like_a_formula_gets_a_quote_in_a_cell_and_in_a_csv(string $text): void
    {
        $this->assertSame("'".$text, FormulaGuard::neutralise($text));
        $this->assertSame("'".$text, FormulaGuard::neutraliseInCsv($text));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function plainTexts(): array
    {
        return [
            'empty' => [''],
            'name' => ['Árbol de Navidad'],
            'equals later' => ['Mesa = 2 m'],
            'hyphen and plus inside words' => ['a-b, c+d'],
            'dash after a word' => ['Luz - enero, febrero'],
            'email' => ['ana@example.test'],
            'date' => ['24/12/2026 18:00'],
        ];
    }

    #[DataProvider('plainTexts')]
    public function test_other_texts_stay_as_they_are(string $text): void
    {
        $this->assertSame($text, FormulaGuard::neutralise($text));
        $this->assertSame($text, FormulaGuard::neutraliseInCsv($text));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function textsThatSplit(): array
    {
        return [
            'comma' => ['x,=1+1', "x,'=1+1"],
            'semicolon' => ['x;=1+1', "x;'=1+1"],
            'tab' => ["x\t=1+1", "x\t'=1+1"],
            'line break' => ["x\n@SUM(A1)", "x\n'@SUM(A1)"],
            'carriage return' => ["x\r=1+1", "x\r'=1+1"],
            'Windows line break' => ["x\r\n=1+1", "x\r\n'=1+1"],
            'after a single quote' => ["x,'=1+1", "x,''=1+1"],
            'every one of them' => ['=1,+2;-3', "'=1,'+2;'-3"],
            'quoted' => ['x,"=1+1"', 'x,"\'=1+1"'],
            'after a space' => ['x; =1+1', "x; '=1+1"],
            'quoted after a space' => ['x, "=1"', 'x, "\'=1"'],
            'space at the start' => [' @SUM(A1)', " '@SUM(A1)"],
            'amount after a space' => ['Luz, -5 €', "Luz, '-5 €"],
            'sign with nothing behind it' => ['x, +', "x, '+"],
            'sign with a call after a space' => ['x, +2+cmd|calc!A0', "x, '+2+cmd|calc!A0"],
            'sign with its call past a separator' => [' +1,5+HYPERLINK("x")', ' \'+1,5+HYPERLINK("x")'],
            'sign with its call on another line' => [" +1\n+cmd|calc!A0", " '+1\n'+cmd|calc!A0"],
            'bytes that are not UTF-8' => ["\xF1,=1", "\xF1,'=1"],
        ];
    }

    #[DataProvider('textsThatSplit')]
    public function test_in_a_csv_what_follows_a_separator_is_guarded_too(string $text, string $guarded): void
    {
        $this->assertSame($guarded, FormulaGuard::neutraliseInCsv($text));
    }

    #[DataProvider('textsThatSplit')]
    public function test_no_cell_starts_a_formula_whatever_the_file_is_split_by(string $text, string $guarded): void
    {
        foreach ([';', ',', "\t"] as $written) {
            $file = $this->file();
            fputcsv($file, ['Ana', FormulaGuard::neutraliseInCsv($text), 'fin'], separator: $written, escape: '');

            foreach ([';', ',', "\t"] as $read) {
                rewind($file);

                while (is_array($row = fgetcsv($file, separator: $read, escape: ''))) {
                    foreach ($row as $cell) {
                        $this->assertDoesNotMatchRegularExpression('/^[ "]*[=+\-@]/', (string) $cell);
                    }
                }
            }

            rewind($file);
            $this->assertSame(['Ana', $guarded, 'fin'], fgetcsv($file, separator: $written, escape: ''));
        }
    }

    /**
     * Split by commas, the second column goes on with the cell the first one started: +";"&cmd|...
     */
    public function test_two_columns_do_not_make_a_formula_together(): void
    {
        $file = $this->file();
        fputcsv($file, ['Ana', ...array_map(FormulaGuard::neutraliseInCsv(...), ['x, +', "&cmd|'/C calc'!A0,fin"])], separator: ';', escape: '');
        rewind($file);

        $this->assertSame(['Ana;"x', " '+\";\"&cmd|'/C calc'!A0", 'fin"'], fgetcsv($file, separator: ',', escape: ''));
    }

    /**
     * Looking ahead from every sign to the end took 16 seconds with a text like this
     */
    public function test_a_very_long_text_takes_no_longer_than_reading_it(): void
    {
        $text = str_repeat(', +', 70_000);
        $start = hrtime(true);

        $this->assertSame(str_repeat(", '+", 70_000), FormulaGuard::neutraliseInCsv($text));
        $this->assertLessThan(2.0, (hrtime(true) - $start) / 1e9);
    }

    /**
     * @return resource
     */
    private function file()
    {
        return fopen('php://temp', 'w+b') ?: $this->fail('No temporary stream');
    }
}
