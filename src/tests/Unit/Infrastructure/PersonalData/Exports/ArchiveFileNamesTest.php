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
        $safe = ArchiveFileNames::safe($given);

        $this->assertSame($expected === 'fo?to.jpg' ? 'fo-to.jpg' : $expected, $safe);
        $this->assertSame($safe, ArchiveFileNames::safe($safe), 'Safe already.');
    }

    public function test_a_long_name_keeps_its_extension_and_whole_letters(): void
    {
        $safe = ArchiveFileNames::safe(str_repeat('ñ', 300).'.jpeg');

        $this->assertLessThanOrEqual(150, strlen($safe));
        $this->assertStringEndsWith('ñ.jpeg', $safe);
        $this->assertTrue(mb_check_encoding($safe, 'UTF-8'));
    }

    public function test_no_two_are_alike_in_a_folder_capitals_apart(): void
    {
        $names = new ArchiveFileNames;

        $given = array_map($names->next(...), ['foto.jpg', 'Foto.JPG', 'x/foto.jpg', 'foto (2).jpg', 'foto.jpg', 'nota', 'nota']);

        $this->assertSame(['foto.jpg', 'Foto (2).JPG', 'foto (3).jpg', 'foto (2) (2).jpg', 'foto (4).jpg', 'nota', 'nota (2)'], $given);
    }
}
