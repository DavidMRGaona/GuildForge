<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Spreadsheets;

use App\Application\Spreadsheets\DTOs\SpreadsheetTemplateDTO;
use App\Application\Spreadsheets\Enums\SpreadsheetFormat;
use App\Infrastructure\Spreadsheets\OpenSpoutSpreadsheetReader;
use App\Infrastructure\Spreadsheets\OpenSpoutSpreadsheetWriter;
use DOMDocument;
use DOMElement;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class OpenSpoutSpreadsheetWriterTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function test_it_writes_a_template_the_reader_reads_back(): void
    {
        $bytes = (new OpenSpoutSpreadsheetWriter)->write(new SpreadsheetTemplateDTO(
            headers: ['Nombre', 'Email', 'Fecha de alta', 'Cuota'],
            rows: [['Ana Pérez', 'ana@example.org', '2025-01-31', 25.5], ['Luis', null, null, 30]],
            sheetName: 'Socios',
        ));

        $this->assertStringStartsWith("PK\x03\x04", $bytes);

        $sheet = (new OpenSpoutSpreadsheetReader)->read($this->store($bytes));

        $this->assertSame(SpreadsheetFormat::Xlsx, $sheet->format);
        $this->assertSame(['Nombre', 'Email', 'Fecha de alta', 'Cuota'], $sheet->headers);
        $this->assertSame(
            ['Nombre' => 'Ana Pérez', 'Email' => 'ana@example.org', 'Fecha de alta' => '2025-01-31', 'Cuota' => '25.5'],
            $sheet->rows[0]->values,
        );
        $this->assertSame(['Nombre' => 'Luis', 'Email' => '', 'Fecha de alta' => '', 'Cuota' => '30'], $sheet->rows[1]->values);
    }

    public function test_a_template_may_have_only_the_header(): void
    {
        $bytes = (new OpenSpoutSpreadsheetWriter)->write(new SpreadsheetTemplateDTO(headers: ['Nombre']));

        $this->assertStringContainsString('Nombre', $this->entry($bytes, 'xl/worksheets/sheet1.xml'));
    }

    public function test_text_that_looks_like_a_formula_stays_text(): void
    {
        $bytes = (new OpenSpoutSpreadsheetWriter)->write(new SpreadsheetTemplateDTO(
            headers: ['Nombre'],
            rows: [['=HYPERLINK("https://evil.example.com","Pulsa")']],
        ));

        $this->assertStringNotContainsString('<f>', $this->entry($bytes, 'xl/worksheets/sheet1.xml'));

        $sheet = (new OpenSpoutSpreadsheetReader)->read($this->store($bytes));
        $this->assertSame('=HYPERLINK("https://evil.example.com","Pulsa")', $sheet->rows[0]->value('Nombre'));
    }

    /**
     * XML has no way to write U+FFFE and U+FFFF: openspout writes them as `_xFFFF_`, which a program
     * that does not know the escape shows as it is (core#1329)
     */
    public function test_characters_xml_cannot_hold_are_left_out(): void
    {
        $dirty = (new OpenSpoutSpreadsheetWriter)->write(new SpreadsheetTemplateDTO(
            headers: ["Título\u{FFFE}", 'Notas'],
            rows: [["Partida de los \u{FFFF}sábados\u{FFFE}", "\u{FFFF}"], ['Otra', 3]],
            sheetName: "Acti\u{FFFF}vidades",
        ));
        $clean = (new OpenSpoutSpreadsheetWriter)->write(new SpreadsheetTemplateDTO(
            headers: ['Título', 'Notas'],
            rows: [['Partida de los sábados', ''], ['Otra', 3]],
            sheetName: 'Actividades',
        ));

        // Column widths included
        foreach (['xl/worksheets/sheet1.xml', 'xl/workbook.xml'] as $entry) {
            $this->assertSame($this->entry($clean, $entry), $this->entry($dirty, $entry));
            $this->assertTrue((new DOMDocument)->loadXML($this->entry($dirty, $entry)));
        }

        $sheet = (new OpenSpoutSpreadsheetReader)->read($this->store($dirty));
        $this->assertSame(['Título', 'Notas'], $sheet->headers);
        $this->assertSame(['Título' => 'Partida de los sábados', 'Notas' => ''], $sheet->rows[0]->values);
    }

    /**
     * What is left once they are out may not name a sheet: nothing, or a quote at an end
     */
    #[TestWith(["\u{FFFF}\u{FFFE}", 'Hoja1'])]
    #[TestWith(["\u{FFFF}'\u{FFFF}", 'Hoja1'])]
    #[TestWith(["\u{FFFF}'Socios'\u{FFFE}", 'Socios'])]
    public function test_a_sheet_name_left_without_a_valid_name_does_not_break_the_file(string $name, string $written): void
    {
        $bytes = (new OpenSpoutSpreadsheetWriter)->write(new SpreadsheetTemplateDTO(headers: ['Nombre'], rows: [['Ana']], sheetName: $name));

        $this->assertStringContainsString('<sheet name="'.$written.'"', $this->entry($bytes, 'xl/workbook.xml'));
        $this->assertSame('Ana', (new OpenSpoutSpreadsheetReader)->read($this->store($bytes))->rows[0]->value('Nombre'));
    }

    #[TestWith(['Crónica del torneo & "final" <2026>'])]
    #[TestWith(['Partida 🎲 👨‍👩‍👧 y 𝔘𝔫𝔦𝔠𝔬𝔡𝔢'])]
    #[TestWith(['Escrito a mano: _xFFFF_ y _x0041_'])]
    #[TestWith(["Al lado: \u{FFFD}\u{FFFC}\u{1FFFE}"])]
    public function test_any_other_text_is_written_as_it_is(string $text): void
    {
        $bytes = (new OpenSpoutSpreadsheetWriter)->write(new SpreadsheetTemplateDTO(headers: ['Nombre'], rows: [[$text]]));

        $this->assertTrue((new DOMDocument)->loadXML($this->entry($bytes, 'xl/worksheets/sheet1.xml')));
        $this->assertSame($text, (new OpenSpoutSpreadsheetReader)->read($this->store($bytes))->rows[0]->value('Nombre'));
    }

    public function test_the_header_is_bold_and_stays_in_view(): void
    {
        $bytes = (new OpenSpoutSpreadsheetWriter)->write(new SpreadsheetTemplateDTO(headers: ['Nombre', 'Email'], rows: [['Ana', 'ana@example.org']]));

        $sheetXml = $this->entry($bytes, 'xl/worksheets/sheet1.xml');
        $this->assertMatchesRegularExpression('/<pane[^>]*ySplit="1"[^>]*state="frozen"/', $sheetXml);
        $this->assertStringContainsString('<b/>', $this->entry($bytes, 'xl/styles.xml'));
        $this->assertStringContainsString('<col ', $sheetXml, 'Columns get a width that fits their text');
        $this->assertStringContainsString('name="Hoja1"', $this->entry($bytes, 'xl/workbook.xml'));
    }

    /**
     * openspout fills them in with its own name and «Untitled Spreadsheet» (core#1330)
     */
    public function test_without_title_and_author_the_properties_are_empty(): void
    {
        $bytes = (new OpenSpoutSpreadsheetWriter)->write(new SpreadsheetTemplateDTO(['Nombre'], [['Ana']], 'Socios'));

        $this->assertSame(
            ['title' => '', 'subject' => '', 'creator' => '', 'lastModifiedBy' => '', 'keywords' => '', 'description' => '', 'category' => '', 'language' => ''],
            $this->textProperties($bytes),
        );
        $this->assertNothingNamesTheLibrary($bytes);
    }

    public function test_the_properties_hold_the_title_and_the_author(): void
    {
        $bytes = (new OpenSpoutSpreadsheetWriter)->write(new SpreadsheetTemplateDTO(
            headers: ['Nombre'],
            rows: [['Ana']],
            title: 'Memoria de actividades 2026',
            author: 'Asociación de ejemplo',
        ));

        $this->assertSame(
            ['title' => 'Memoria de actividades 2026', 'subject' => '', 'creator' => 'Asociación de ejemplo', 'lastModifiedBy' => '', 'keywords' => '', 'description' => '', 'category' => '', 'language' => ''],
            $this->textProperties($bytes),
        );
        $this->assertNothingNamesTheLibrary($bytes);
    }

    public function test_the_title_and_the_author_go_one_without_the_other(): void
    {
        $titled = $this->textProperties((new OpenSpoutSpreadsheetWriter)->write(new SpreadsheetTemplateDTO(['Nombre'], title: 'Memoria')));
        $signed = $this->textProperties((new OpenSpoutSpreadsheetWriter)->write(new SpreadsheetTemplateDTO(['Nombre'], author: 'Asociación')));

        $this->assertSame(['Memoria', ''], [$titled['title'], $titled['creator']]);
        $this->assertSame(['', 'Asociación'], [$signed['title'], $signed['creator']]);
    }

    /**
     * openspout writes the properties without escaping them
     */
    #[TestWith(['Crónica del torneo & "final" <2026> de l\'Horta', 'Crónica del torneo & "final" <2026> de l\'Horta'])]
    #[TestWith(['</dc:title><dc:title>Otro', '</dc:title><dc:title>Otro'])]
    #[TestWith(['Ya escrito: &amp; y _x0041_', 'Ya escrito: &amp; y _x0041_'])]
    #[TestWith(['Partida 🎲 👨‍👩‍👧', 'Partida 🎲 👨‍👩‍👧'])]
    #[TestWith(["Memo\u{FFFF}ria\u{FFFE}", 'Memoria'])]
    #[TestWith(["\u{FFFF}\u{FFFE}", ''])]
    public function test_any_title_and_author_are_written_as_text(string $text, string $written): void
    {
        $bytes = (new OpenSpoutSpreadsheetWriter)->write(new SpreadsheetTemplateDTO(['Nombre'], [['Ana']], title: $text, author: $text));

        $properties = $this->textProperties($bytes);
        $this->assertSame($written, $properties['title']);
        $this->assertSame($written, $properties['creator']);
    }

    public function test_the_reader_does_not_notice_the_properties(): void
    {
        $with = (new OpenSpoutSpreadsheetWriter)->write(new SpreadsheetTemplateDTO(['Nombre'], [['Ana']], title: 'Socios & <más>', author: 'Asociación'));
        $without = (new OpenSpoutSpreadsheetWriter)->write(new SpreadsheetTemplateDTO(['Nombre'], [['Ana']]));

        $this->assertEquals(
            (new OpenSpoutSpreadsheetReader)->read($this->store($without)),
            (new OpenSpoutSpreadsheetReader)->read($this->store($with)),
        );
    }

    public function test_no_temporary_file_outlives_a_write(): void
    {
        $root = (string) tempnam(sys_get_temp_dir(), 'gf-sheet-test-');
        unlink($root);
        mkdir($root);

        try {
            (new OpenSpoutSpreadsheetWriter(temporaryRoot: $root))->write(new SpreadsheetTemplateDTO(headers: ['Nombre'], rows: [['Ana']]));

            $this->assertSame(['.', '..'], scandir($root));
        } finally {
            @rmdir($root);
        }
    }

    /**
     * Every property of docProps/core.xml that is a text, by name: all but the dates and the revision
     *
     * @return array<string, string>
     */
    private function textProperties(string $bytes): array
    {
        $document = new DOMDocument;
        $this->assertTrue($document->loadXML($this->entry($bytes, 'docProps/core.xml')));

        $properties = [];

        foreach ($document->documentElement->childNodes ?? [] as $node) {
            if ($node instanceof DOMElement && ! in_array($node->localName, ['created', 'modified', 'revision'], true)) {
                $this->assertArrayNotHasKey((string) $node->localName, $properties);
                $properties[(string) $node->localName] = $node->textContent;
            }
        }

        return $properties;
    }

    private function assertNothingNamesTheLibrary(string $bytes): void
    {
        $app = new DOMDocument;
        $this->assertTrue($app->loadXML($this->entry($bytes, 'docProps/app.xml')));
        $this->assertSame('', $app->getElementsByTagName('Application')->item(0)?->textContent);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->store($bytes)));

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);
            $this->assertNotSame('docProps/custom.xml', $name);
            $this->assertDoesNotMatchRegularExpression('/openspout|untitled/i', $name.$zip->getFromIndex($index), $name);
        }

        $zip->close();
    }

    private function entry(string $bytes, string $name): string
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->store($bytes)));
        $contents = $zip->getFromName($name);
        $zip->close();
        $this->assertIsString($contents);

        return $contents;
    }

    private function store(string $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'gf-sheet-test-');
        file_put_contents($path, $bytes);
        $this->temporaryFiles[] = $path;

        return $path;
    }
}
