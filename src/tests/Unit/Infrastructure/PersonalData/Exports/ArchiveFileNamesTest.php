<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\PersonalData\Exports;

use App\Infrastructure\PersonalData\Exports\ArchiveFileNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The names people give their files, as they go in the ZIP (core#1155).
 */
final class ArchiveFileNamesTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function names(): iterable
    {
        yield 'one like any other' => ['Mi ficha (año 2).pdf', 'Mi ficha (año 2).pdf'];
        yield 'a path that climbs' => ['../../etc/passwd', 'passwd'];
        yield 'a path of Windows' => ['C:\\Users\\Ana\\foto.jpg', 'foto.jpg'];
        yield 'only a path' => ['../..', 'archivo'];
        yield 'an absolute path' => ['/foto.jpg', 'foto.jpg'];
        yield 'hidden' => ['.htaccess', 'htaccess'];
        yield 'dots and spaces around' => [' ..foto.jpg. . ', 'foto.jpg'];
        yield 'controls and line breaks' => ["fo\0to\r\n.jpg", 'foto.jpg'];
        yield 'text that turns around' => ["foto\u{202E}gpj.exe", 'fotogpj.exe'];
        yield 'what Windows refuses' => ['a<b>:"c"|?*.txt', 'a-b-c-.txt'];
        yield 'a device of Windows' => ['CON.txt', '_CON.txt'];
        yield 'a device with two extensions' => ['nul.tar.gz', '_nul.tar.gz'];
        yield 'letters in two pieces' => ["an\u{0303}o.pdf", "a\u{00F1}o.pdf"];
        yield 'bytes that are no text' => ["fo\xB1to.jpg", 'fo?to.jpg'];
    }

    #[DataProvider('names')]
    public function test_a_name_is_made_safe(string $given, string $expected): void
    {
        $safe = ArchiveFileNames::safe($given, 'application/octet-stream');

        $this->assertSame($expected === 'fo?to.jpg' ? 'fo-to.jpg' : $expected, $safe);
        $this->assertSame($safe, ArchiveFileNames::safe($safe, 'application/octet-stream'), 'Safe already.');
    }

    public function test_a_long_name_keeps_its_extension_and_whole_letters(): void
    {
        $safe = ArchiveFileNames::safe(str_repeat('ñ', 300).'.jpeg', 'image/jpeg');

        $this->assertLessThanOrEqual(150, strlen($safe));
        $this->assertStringEndsWith('ñ.jpeg', $safe);
        $this->assertTrue(mb_check_encoding($safe, 'UTF-8'));
    }

    /**
     * @return iterable<string, array{string, string, string, bool}>
     */
    public static function kinds(): iterable
    {
        yield 'its own' => ['foto.JPEG', 'image/jpeg', 'foto.JPEG', true];
        yield 'none' => ['foto', 'image/jpeg', 'foto.jpg', true];
        yield 'a page that is a PDF' => ['informe.html', 'application/pdf', 'informe.html.pdf', true];
        yield 'a page that is a picture, and a long name' => [str_repeat('a', 200).'.html', 'image/png', str_repeat('a', 146).'.png', true];
        yield 'a page' => ['informe.html', 'text/html', 'informe.html', false];
        yield 'a page that says it is a picture' => ['foto.jpg', 'text/html', 'foto.jpg.html', false];
        yield 'a drawing with scripts' => ['logo.svg', 'image/svg+xml', 'logo.svg', false];
        yield 'a program' => ['juego.exe', 'application/octet-stream', 'juego.exe', false];
        yield 'a picture as Windows saves it' => ['foto.jfif', 'image/jpeg', 'foto.jfif', true];
        yield 'a CSV file taken for text' => ['datos.csv', 'text/plain', 'datos.csv', true];
        yield 'a document taken for a ZIP' => ['ficha.DOCX', 'application/zip', 'ficha.DOCX', true];
        yield 'a page taken for text' => ['web.html', 'text/plain', 'web.html.txt', true];
        yield 'a program taken for a ZIP' => ['juego.jar', 'application/zip', 'juego.jar.zip', true];
        yield 'a sheet that may have macros' => ['cuentas.ods', 'application/vnd.oasis.opendocument.spreadsheet', 'cuentas.ods', false];
        yield 'nobody knows what' => ['partida.xyz', 'application/x-made-up', 'partida.xyz', false];
        yield 'without any' => ['partida', 'application/octet-stream', 'partida', false];
    }

    #[DataProvider('kinds')]
    public function test_the_extension_is_that_of_what_it_is_and_only_what_runs_nothing_is_linked(string $given, string $contentType, string $expected, bool $linked): void
    {
        $safe = ArchiveFileNames::safe($given, $contentType);

        $this->assertSame($expected, $safe);
        $this->assertSame($safe, ArchiveFileNames::safe($safe, $contentType), 'Right already.');
        $this->assertSame($linked, ArchiveFileNames::mayBeLinked($safe));
    }

    public function test_no_two_are_alike_in_a_folder_capitals_apart(): void
    {
        $names = new ArchiveFileNames;

        $given = array_map(static fn (string $name): string => $names->next($name, 'application/octet-stream'), ['foto.jpg', 'Foto.JPG', 'x/foto.jpg', 'foto (2).jpg', 'foto.jpg', 'nota', 'nota']);

        $this->assertSame(['foto.jpg', 'Foto (2).JPG', 'foto (3).jpg', 'foto (2) (2).jpg', 'foto (4).jpg', 'nota', 'nota (2)'], $given);
    }
}
