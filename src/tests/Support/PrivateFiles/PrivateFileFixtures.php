<?php

declare(strict_types=1);

namespace Tests\Support\PrivateFiles;

use RuntimeException;
use ZipArchive;

/**
 * Small files of every kind the private file store takes (core#1015), written to temporary paths that
 * removePrivateFileFixtures() deletes. For core and module tests.
 */
trait PrivateFileFixtures
{
    /** @var list<string> */
    private array $privateFileFixturePaths = [];

    protected function fixture(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'private-file-');

        if ($path === false || file_put_contents($path, $contents) === false) {
            throw new RuntimeException('Could not write a fixture.');
        }

        $this->privateFileFixturePaths[] = $path;

        return $path;
    }

    protected function pdfFixture(string $body = 'fixture'): string
    {
        return $this->fixture("%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\n% {$body}\ntrailer<</Root 1 0 R>>\n%%EOF\n");
    }

    /**
     * @param  array<string, string>  $extra  more entries of the package
     */
    protected function xlsxFixture(
        string $mainContentType = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml',
        array $extra = [],
        string $extraOverride = '',
        string $name = 'book.xlsx',
    ): string {
        return $this->zipFixture([
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="xml" ContentType="application/xml"/>'
                .$extraOverride
                .'<Override PartName="/xl/workbook.xml" ContentType="'.$mainContentType.'"/></Types>',
            'xl/workbook.xml' => '<workbook/>',
            ...$extra,
        ], $name);
    }

    /**
     * @param  array<string, string>  $extra  more entries of the package
     */
    protected function odsFixture(string $mimeType = 'application/vnd.oasis.opendocument.spreadsheet', array $extra = []): string
    {
        return $this->zipFixture(['mimetype' => $mimeType, 'content.xml' => '<office:document-content/>', ...$extra]);
    }

    /**
     * @param  array<string, string>  $entries  in the order they are added
     */
    protected function zipFixture(array $entries, string $name = 'archive.zip'): string
    {
        $directory = sys_get_temp_dir().'/private-file-'.bin2hex(random_bytes(6));
        mkdir($directory);
        $path = $directory.'/'.$name;
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($entries as $entry => $contents) {
            $zip->addFromString($entry, $contents);

            if ($entry === 'mimetype') {
                $zip->setCompressionName($entry, ZipArchive::CM_STORE);
            }
        }

        $zip->close();
        $this->privateFileFixturePaths[] = $path;
        $this->privateFileFixturePaths[] = $directory;

        return $path;
    }

    protected function removePrivateFileFixtures(): void
    {
        foreach ($this->privateFileFixturePaths as $path) {
            if (is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                @rmdir($path);
            }
        }

        $this->privateFileFixturePaths = [];
    }
}
