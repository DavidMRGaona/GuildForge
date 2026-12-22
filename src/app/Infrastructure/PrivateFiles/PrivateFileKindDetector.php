<?php

declare(strict_types=1);

namespace App\Infrastructure\PrivateFiles;

use App\Domain\PrivateFiles\PrivateFileKind;
use App\Domain\PrivateFiles\PrivateFileRules;
use finfo;
use Throwable;
use ZipArchive;

/**
 * What a file is, read from its bytes (core#1015). A PDF opens with its signature; a workbook is a ZIP
 * package whose main part is an ordinary spreadsheet (never a macro-enabled one, and with no macro project
 * inside); an OpenDocument spreadsheet is a ZIP whose first entry is `mimetype` naming it, with no Basic or
 * script folder; an image is a JPEG, PNG or WebP by the same detector as AcceptedImageFormat (core#1025),
 * never another format (HEIC, AVIF, TIFF, GIF…), whose metadata the site cannot remove; a CSV is text in
 * UTF-8 or Windows-1252 with no control character but tab and line breaks and no markup (an HTML page, an
 * SVG, a flat XML OpenDocument with Basic macros). A workbook carrying embedded OLE objects or Excel 4 macro
 * sheets is refused like a macro-enabled one. The name and the type a browser claims are never read. Only
 * the package's index entries are inflated, each up to a small size, so a ZIP bomb costs nothing here.
 */
final class PrivateFileKindDetector
{
    private const string ZIP_SIGNATURE = "PK\x03\x04";

    private const string PDF_SIGNATURE = '%PDF-';

    /** Largest `[Content_Types].xml` or `mimetype` entry read */
    private const int INDEX_ENTRY_BYTES = 1024 * 1024;

    private const string WORKBOOK_CONTENT_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml';

    private const string ODS_MIME_TYPE = 'application/vnd.oasis.opendocument.spreadsheet';

    /** Content types that mean a package carries macros or other executable content (lower case) */
    private const array MACRO_CONTENT_TYPES = ['macroenabled', 'vbaproject', 'activex', 'oleobject', 'macrosheet'];

    /** Markup a CSV never holds (lower case) */
    private const array MARKUP_MARKERS = ['<?xml', '<html', '<svg', '<script', 'office:document'];

    /** Bytes Windows-1252 leaves undefined */
    private const string WINDOWS_1252_UNDEFINED = "\x81\x8D\x8F\x90\x9D";

    /**
     * The kind of the file among those asked for, or null when it is none of them (or cannot be read).
     *
     * @param  list<PrivateFileKind>  $accepted
     */
    public function detect(string $path, array $accepted): ?PrivateFileKind
    {
        $kind = $this->kindOf($path);

        return $kind instanceof PrivateFileKind && in_array($kind, $accepted, true) ? $kind : null;
    }

    private function kindOf(string $path): ?PrivateFileKind
    {
        try {
            if (! is_file($path) || ! is_readable($path)) {
                return null;
            }

            $size = filesize($path);

            // Never more than the store takes: the CSV check reads the whole file
            if ($size === false || $size === 0 || $size > PrivateFileRules::MAX_BYTES) {
                return null;
            }

            $head = (string) file_get_contents($path, length: 8);

            return match (true) {
                str_starts_with($head, self::PDF_SIGNATURE) => PrivateFileKind::Pdf,
                str_starts_with($head, self::ZIP_SIGNATURE) => $this->packageKind($path),
                default => $this->imageKind($path) ?? ($this->isText($path) ? PrivateFileKind::Csv : null),
            };
        } catch (Throwable) {
            return null;
        }
    }

    private function imageKind(string $path): ?PrivateFileKind
    {
        $type = (new finfo(FILEINFO_MIME_TYPE))->file($path);

        return array_find(
            PrivateFileKind::cases(),
            static fn (PrivateFileKind $kind): bool => $kind->isImage() && $kind->mimeType() === $type,
        );
    }

    private function packageKind(string $path): ?PrivateFileKind
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }

        try {
            if ($zip->getNameIndex(0) === 'mimetype') {
                return $this->entry($zip, 'mimetype') === self::ODS_MIME_TYPE && ! $this->hasOpenDocumentMacros($zip)
                    ? PrivateFileKind::Ods
                    : null;
            }

            return $this->isPlainWorkbook($zip) ? PrivateFileKind::Xlsx : null;
        } finally {
            $zip->close();
        }
    }

    private function isPlainWorkbook(ZipArchive $zip): bool
    {
        $types = $this->entry($zip, '[Content_Types].xml');

        if ($types === null || $zip->locateName('xl/vbaProject.bin', ZipArchive::FL_NOCASE) !== false) {
            return false;
        }

        $lower = strtolower($types);

        if (array_any(self::MACRO_CONTENT_TYPES, static fn (string $marker): bool => str_contains($lower, $marker))) {
            return false;
        }

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            $name = is_string($name) ? strtolower($name) : '';

            // A macro project or an embedded OLE object, wherever the package puts it
            if (str_ends_with($name, '.bin') && (str_contains($name, 'vba') || str_contains($name, 'oleobject'))) {
                return false;
            }
        }

        return str_contains($types, '"'.self::WORKBOOK_CONTENT_TYPE.'"');
    }

    private function hasOpenDocumentMacros(ZipArchive $zip): bool
    {
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);

            if (is_string($name) && (str_starts_with($name, 'Basic/') || str_starts_with($name, 'Scripts/'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * An index entry of the package, or null when it is missing or larger than an index ever is.
     */
    private function entry(ZipArchive $zip, string $name): ?string
    {
        $stat = $zip->statName($name);

        if ($stat === false || $stat['size'] > self::INDEX_ENTRY_BYTES) {
            return null;
        }

        $contents = $zip->getFromName($name, self::INDEX_ENTRY_BYTES);

        return is_string($contents) ? $contents : null;
    }

    private function isText(string $path): bool
    {
        $contents = file_get_contents($path);

        if (! is_string($contents) || $contents === '') {
            return false;
        }

        // Tab, line feed, form feed and carriage return are the only control characters text keeps
        if (preg_match('/[\x00-\x08\x0B\x0E-\x1F\x7F]/', $contents) === 1) {
            return false;
        }

        if (! mb_check_encoding($contents, 'UTF-8') && strpbrk($contents, self::WINDOWS_1252_UNDEFINED) !== false) {
            return false;
        }

        return ! $this->isMarkup($contents);
    }

    /**
     * A page, an image or a document in markup, which a browser or an office suite would run or draw.
     */
    private function isMarkup(string $contents): bool
    {
        $start = ltrim(str_starts_with($contents, "\xEF\xBB\xBF") ? substr($contents, 3) : $contents);

        if (str_starts_with($start, '<')) {
            return true;
        }

        $lower = strtolower($contents);

        return array_any(self::MARKUP_MARKERS, static fn (string $marker): bool => str_contains($lower, $marker));
    }
}
