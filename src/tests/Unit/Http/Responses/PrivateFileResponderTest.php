<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Responses;

use App\Domain\PrivateFiles\Exceptions\PrivateFileUnavailableException;
use App\Domain\PrivateFiles\PrivateFileKind;
use App\Http\Responses\PrivateFileResponder;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\PrivateFiles\InMemoryPrivateFileStore;
use Tests\TestCase;

final class PrivateFileResponderTest extends TestCase
{
    public function test_a_pdf_opens_in_the_browser_with_its_type_and_a_name_from_the_title(): void
    {
        $store = new InMemoryPrivateFileStore;
        $path = $store->put('transparency/documents/', '%PDF-1.4 minutes', PrivateFileKind::Pdf)->path;

        $response = (new PrivateFileResponder($store))->respond($path, PrivateFileKind::Pdf, 'Acta de la asamblea 2026');

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame('inline; filename="Acta de la asamblea 2026.pdf"', $response->headers->get('Content-Disposition'));
        $this->assertSame('%PDF-1.4 minutes', $this->body($response));
    }

    #[DataProvider('images')]
    public function test_an_image_opens_in_the_browser_with_its_type_and_is_never_cached_or_sniffed(PrivateFileKind $kind, string $type, string $name): void
    {
        $store = new InMemoryPrivateFileStore;
        $path = $store->put('treasury/vouchers/', 'picture', $kind)->path;

        $response = (new PrivateFileResponder($store))->respond($path, $kind, 'Tique de la compra');

        $this->assertSame($type, $response->headers->get('Content-Type'));
        $this->assertSame('inline; filename="'.$name.'"', $response->headers->get('Content-Disposition'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('picture', $this->body($response));
    }

    /**
     * @return array<string, array{PrivateFileKind, string, string}>
     */
    public static function images(): array
    {
        return [
            'JPEG' => [PrivateFileKind::Jpeg, 'image/jpeg', 'Tique de la compra.jpg'],
            'PNG' => [PrivateFileKind::Png, 'image/png', 'Tique de la compra.png'],
            'WebP' => [PrivateFileKind::Webp, 'image/webp', 'Tique de la compra.webp'],
        ];
    }

    public function test_a_spreadsheet_is_saved_as_an_attachment(): void
    {
        $store = new InMemoryPrivateFileStore;
        $path = $store->put('transparency/documents/', "a;b\n1;2\n", PrivateFileKind::Csv)->path;

        $response = (new PrivateFileResponder($store))->respond($path, PrivateFileKind::Csv, 'Cuentas');

        $this->assertSame('text/csv', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename=Cuentas.csv', $response->headers->get('Content-Disposition'));
    }

    public function test_the_answer_is_never_cached_indexed_or_sniffed(): void
    {
        $store = new InMemoryPrivateFileStore;
        $path = $store->put('transparency/documents/', 'PK...', PrivateFileKind::Xlsx)->path;

        $response = (new PrivateFileResponder($store))->respond($path, PrivateFileKind::Xlsx, 'Presupuesto');

        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function test_the_name_keeps_accents_with_an_ascii_fallback_and_drops_what_could_break_the_header(): void
    {
        $store = new InMemoryPrivateFileStore;
        $path = $store->put('transparency/documents/', '%PDF-1.4', PrivateFileKind::Pdf)->path;

        $response = (new PrivateFileResponder($store))->respond($path, PrivateFileKind::Pdf, "Año \"2026\"/2027\r\n\u{202E}fdp.exe");

        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringStartsWith('inline; filename="Ano -2026-2027 fdp.exe.pdf"', $disposition);
        $this->assertStringContainsString("filename*=utf-8''A%C3%B1o%20-2026-2027%20fdp.exe.pdf", $disposition);
        $this->assertStringNotContainsString("\r", $disposition);
    }

    public function test_a_title_with_nothing_usable_gets_a_neutral_name(): void
    {
        $store = new InMemoryPrivateFileStore;
        $path = $store->put('transparency/documents/', '%PDF-1.4', PrivateFileKind::Pdf)->path;

        $response = (new PrivateFileResponder($store))->respond($path, PrivateFileKind::Pdf, " ./\\ \u{200F}");

        $this->assertSame('inline; filename=documento.pdf', $response->headers->get('Content-Disposition'));
    }

    public function test_a_long_title_is_cut(): void
    {
        $store = new InMemoryPrivateFileStore;
        $path = $store->put('transparency/documents/', '%PDF-1.4', PrivateFileKind::Pdf)->path;

        $response = (new PrivateFileResponder($store))->respond($path, PrivateFileKind::Pdf, str_repeat('a', 300));

        $this->assertSame('inline; filename='.str_repeat('a', 120).'.pdf', $response->headers->get('Content-Disposition'));
    }

    public function test_a_file_the_store_cannot_hand_over_throws_before_anything_is_sent(): void
    {
        $this->expectException(PrivateFileUnavailableException::class);

        (new PrivateFileResponder(new InMemoryPrivateFileStore))->respond('transparency/documents/0f8fad5b-d9cb-469f-a165-70867728950e', PrivateFileKind::Pdf, 'Acta');
    }

    private function body(StreamedResponse $response): string
    {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }
}
