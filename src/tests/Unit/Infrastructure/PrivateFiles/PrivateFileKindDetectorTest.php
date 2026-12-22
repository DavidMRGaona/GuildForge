<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\PrivateFiles;

use App\Domain\PrivateFiles\PrivateFileKind;
use App\Infrastructure\PrivateFiles\PrivateFileKindDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\PrivateFiles\PrivateFileFixtures;

final class PrivateFileKindDetectorTest extends TestCase
{
    use PrivateFileFixtures;

    protected function tearDown(): void
    {
        $this->removePrivateFileFixtures();

        parent::tearDown();
    }

    public function test_a_pdf_is_read_from_its_signature(): void
    {
        $this->assertSame(PrivateFileKind::Pdf, $this->detect($this->pdfFixture()));
    }

    public function test_a_pdf_signature_must_open_the_file(): void
    {
        $path = $this->fixture("junk\n%PDF-1.7\n");

        $this->assertNull((new PrivateFileKindDetector)->detect($path, [PrivateFileKind::Pdf]));
    }

    public function test_a_workbook_is_an_xlsx_whatever_its_name(): void
    {
        $this->assertSame(PrivateFileKind::Xlsx, $this->detect($this->xlsxFixture(name: 'report.pdf')));
    }

    public function test_a_macro_enabled_workbook_is_refused(): void
    {
        $this->assertNull($this->detect($this->xlsxFixture(mainContentType: 'application/vnd.ms-excel.sheet.macroEnabled.main+xml')));
    }

    public function test_a_workbook_holding_a_macro_project_is_refused(): void
    {
        $this->assertNull($this->detect($this->xlsxFixture(extra: ['xl/vbaProject.bin' => 'macros'])));
    }

    public function test_a_workbook_declaring_a_macro_project_is_refused(): void
    {
        $this->assertNull($this->detect($this->xlsxFixture(extraOverride: '<Default Extension="bin" ContentType="application/vnd.ms-office.vbaProject"/>')));
    }

    public function test_a_workbook_with_a_macro_project_elsewhere_is_refused(): void
    {
        $this->assertNull($this->detect($this->xlsxFixture(extra: ['xl/media/VbaData.bin' => 'macros'])));
    }

    public function test_a_workbook_embedding_an_ole_object_is_refused(): void
    {
        $this->assertNull($this->detect($this->xlsxFixture(extra: ['xl/embeddings/oleObject1.bin' => 'ole'])));
        $this->assertNull($this->detect($this->xlsxFixture(
            extraOverride: '<Default Extension="bin" ContentType="application/vnd.openxmlformats-officedocument.oleObject"/>',
        )));
    }

    public function test_a_workbook_with_an_excel_4_macro_sheet_is_refused(): void
    {
        foreach (['macrosheet', 'intlmacrosheet'] as $sheet) {
            $this->assertNull($this->detect($this->xlsxFixture(
                extraOverride: '<Override PartName="/xl/macrosheets/sheet1.xml" ContentType="application/vnd.ms-excel.'.$sheet.'+xml"/>',
            )), $sheet);
        }
    }

    public function test_a_word_document_is_not_a_workbook(): void
    {
        $this->assertNull($this->detect($this->zipFixture([
            '[Content_Types].xml' => '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>',
            'word/document.xml' => '<document/>',
        ])));
    }

    public function test_an_opendocument_spreadsheet_is_read_from_its_mimetype_entry(): void
    {
        $this->assertSame(PrivateFileKind::Ods, $this->detect($this->odsFixture()));
    }

    public function test_an_opendocument_text_is_not_a_spreadsheet(): void
    {
        $this->assertNull($this->detect($this->odsFixture(mimeType: 'application/vnd.oasis.opendocument.text')));
    }

    public function test_an_opendocument_spreadsheet_with_macros_is_refused(): void
    {
        $this->assertNull($this->detect($this->odsFixture(extra: ['Basic/Standard/Module1.xml' => '<module/>'])));
        $this->assertNull($this->detect($this->odsFixture(extra: ['Scripts/python/run.py' => 'print(1)'])));
    }

    public function test_the_mimetype_entry_must_come_first(): void
    {
        $this->assertNull($this->detect($this->zipFixture([
            'content.xml' => '<office/>',
            'mimetype' => 'application/vnd.oasis.opendocument.spreadsheet',
        ])));
    }

    public function test_an_arbitrary_zip_is_refused(): void
    {
        $this->assertNull($this->detect($this->zipFixture(['notes.txt' => 'hello'])));
    }

    public function test_a_photo_is_read_from_its_bytes(): void
    {
        $this->assertSame(PrivateFileKind::Jpeg, $this->detect($this->jpegFixture()));
        $this->assertSame(PrivateFileKind::Png, $this->detect($this->pngFixture()));
        $this->assertSame(PrivateFileKind::Webp, $this->detect($this->webpFixture()));
    }

    public function test_a_photo_is_refused_where_only_documents_are_taken(): void
    {
        $documents = [PrivateFileKind::Pdf, PrivateFileKind::Xlsx, PrivateFileKind::Ods, PrivateFileKind::Csv];

        foreach ([$this->jpegFixture(), $this->pngFixture(), $this->webpFixture()] as $photo) {
            $this->assertNull((new PrivateFileKindDetector)->detect($photo, $documents));
        }
    }

    #[DataProvider('otherImages')]
    public function test_an_image_the_site_cannot_clean_is_refused(string $contents): void
    {
        $this->assertNull($this->detect($this->fixture($contents)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function otherImages(): array
    {
        $isoBox = static fn (string $brand): string => pack('N', 24).'ftyp'.$brand.pack('N', 0).'mif1'.$brand.str_repeat("\x00", 32);

        return [
            'HEIC' => [$isoBox('heic')],
            'HEIF' => [$isoBox('mif1')],
            'AVIF' => [$isoBox('avif')],
            'TIFF, little endian' => ["II*\x00\x08\x00\x00\x00".str_repeat("\x00", 32)],
            'TIFF, big endian' => ["MM\x00*\x00\x00\x00\x08".str_repeat("\x00", 32)],
            'BMP' => ['BM'.pack('VvvVVVVvv', 58, 0, 0, 54, 40, 1, 1, 1, 24).str_repeat("\x00", 28)],
            'GIF' => ["GIF89a\x01\x00\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02L\x01\x00;"],
            'ICO' => ["\x00\x00\x01\x00\x01\x00\x10\x10\x00\x00\x01\x00\x20\x00".str_repeat("\x00", 32)],
        ];
    }

    public function test_text_in_utf8_is_a_csv(): void
    {
        $this->assertSame(PrivateFileKind::Csv, $this->detect($this->fixture("\xEF\xBB\xBFconcepto;importe\r\nCuota año;25,00\r\n")));
    }

    public function test_text_in_windows_1252_is_a_csv(): void
    {
        $this->assertSame(PrivateFileKind::Csv, $this->detect($this->fixture("concepto;importe\nCuota a\xF1o;25\n")));
    }

    #[DataProvider('notText')]
    public function test_binary_is_not_a_csv(string $contents): void
    {
        $this->assertNull((new PrivateFileKindDetector)->detect($this->fixture($contents), [PrivateFileKind::Csv]));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notText(): array
    {
        return [
            'nul byte' => ["a;b\n1;\x002\n"],
            'control character' => ["a;b\n1;\x072\n"],
            'byte undefined in windows-1252' => ["a;b\n1;\x812\n"],
            'png' => ["\x89PNG\r\n\x1A\n\x00\x00\x00\rIHDR"],
        ];
    }

    #[DataProvider('markup')]
    public function test_markup_is_not_a_csv(string $contents): void
    {
        $this->assertNull($this->detect($this->fixture($contents)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function markup(): array
    {
        return [
            'html page' => ["<!DOCTYPE html>\n<p>hola</p>\n"],
            'html after a byte order mark and spaces' => ["\xEF\xBB\xBF  \n<html><body>x</body></html>"],
            'svg' => ['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
            'xml prolog' => ['<?xml version="1.0"?><root/>'],
            'xml declaration further down' => ["nombre;importe\n<?xml version=\"1.0\"?>\n"],
            'html element further down' => ["nombre;importe\nAna;<HTML>\n"],
            'svg element further down' => ["nombre;importe\nAna;<svg onload=x>\n"],
            'script element further down' => ["nombre;importe\nAna;<script>x</script>\n"],
            'flat opendocument' => ["a;b\n<office:document office:mimetype=\"application/vnd.oasis.opendocument.spreadsheet\">\n"],
        ];
    }

    public function test_text_with_a_less_than_sign_inside_is_still_a_csv(): void
    {
        $this->assertSame(PrivateFileKind::Csv, $this->detect($this->fixture("concepto;importe\nCuotas < 10;5\n")));
    }

    public function test_an_empty_file_is_nothing(): void
    {
        $this->assertNull($this->detect($this->fixture('')));
    }

    public function test_a_missing_file_is_nothing(): void
    {
        $this->assertNull($this->detect('/nonexistent/'.bin2hex(random_bytes(4))));
    }

    public function test_only_the_kinds_asked_for_are_detected(): void
    {
        $detector = new PrivateFileKindDetector;

        $this->assertNull($detector->detect($this->xlsxFixture(), [PrivateFileKind::Pdf]));
        $this->assertSame(PrivateFileKind::Xlsx, $detector->detect($this->xlsxFixture(), [PrivateFileKind::Pdf, PrivateFileKind::Xlsx]));
        // A workbook is never taken for text, even where only CSV is accepted
        $this->assertNull($detector->detect($this->xlsxFixture(), [PrivateFileKind::Csv]));
    }

    private function detect(string $path): ?PrivateFileKind
    {
        return (new PrivateFileKindDetector)->detect($path, PrivateFileKind::cases());
    }
}
