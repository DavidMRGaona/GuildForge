<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Exports;

use Normalizer;
use Symfony\Component\Mime\MimeTypes;

/**
 * Names for the files of a folder of the ZIP (core#1155). Somebody wrote them, on any system: no path, no
 * hidden or misleading character, nothing a system refuses, and no two alike, since some take capitals
 * for the same. The extension is that of what the file is, since whatever opens it goes by it.
 */
final class ArchiveFileNames
{
    /** With room for the folder and a number, whatever system unpacks it */
    private const int MAX_BYTES = 150;

    private const int MAX_EXTENSION_BYTES = 12;

    private const string UNNAMED = 'archivo';

    /**
     * What the page may link: a browser shows it, plays it or saves it, and runs nothing of it. Never HTML
     * nor SVG, which would run from the person's own disk, nor anything a system runs, nor documents that
     * may carry macros under their usual extension (ODS, ODT, ODP).
     */
    private const array LINKED = [
        'pdf', 'jpg', 'jpeg', 'jpe', 'jfif', 'png', 'gif', 'webp', 'avif', 'heic', 'bmp', 'tif', 'tiff',
        'mp3', 'm4a', 'ogg', 'oga', 'opus', 'wav', 'flac', 'mp4', 'm4v', 'webm', 'mov',
        'txt', 'csv', 'xlsx', 'docx', 'pptx', 'zip',
    ];

    /** What a CSV file or a DOCX document may be taken for: true, and less than what their extension says */
    private const array GENERIC = ['text/plain', 'application/zip'];

    /** @var array<string, int> how many times each name, in lower case, was given */
    private array $given = [];

    /**
     * @param  string  $contentType  what the file is; its extension is added to a name that says something else
     */
    public static function safe(#[\SensitiveParameter] string $name, string $contentType): string
    {
        $name = mb_scrub($name, 'UTF-8');
        $name = Normalizer::normalize($name, Normalizer::FORM_C) ?: $name;
        // Some browsers send the whole path. Then controls, and what turns the text around
        $name = (string) preg_replace(['#^.*[/\\\\]#su', '/\p{C}+/u', '/[<>:"|?*]+/u', '/\s+/u'], ['', '', '-', ' '], $name);
        [$stem, $extension] = self::withExtensionOf($contentType, trim($name, ' .'));
        $stem = rtrim(mb_strcut($stem, 0, self::MAX_BYTES - strlen($extension), 'UTF-8'), ' .');

        if ($stem === '') {
            $stem = self::UNNAMED;
        }

        // Windows keeps these for its devices, with any extension
        return (preg_match('/^(?:con|prn|aux|nul|com\d|lpt\d)(?:\.|$)/iD', $stem) === 1 ? '_' : '').$stem.$extension;
    }

    /**
     * The safe name, with a number when the folder already has it.
     */
    public function next(#[\SensitiveParameter] string $name, string $contentType): string
    {
        $safe = self::safe($name, $contentType);
        [$stem, $extension] = self::split($safe);
        $key = mb_strtolower($safe);
        $candidate = $safe;

        while (isset($this->given[mb_strtolower($candidate)])) {
            $this->given[$key]++;
            $candidate = $stem.' ('.$this->given[$key].')'.$extension;
        }

        $this->given[mb_strtolower($candidate)] = 1;

        return $candidate;
    }

    public static function mayBeLinked(string $safeName): bool
    {
        return in_array(strtolower(ltrim(self::split($safeName)[1], '.')), self::LINKED, true);
    }

    /**
     * @return array{string, string}
     */
    private static function withExtensionOf(string $contentType, string $name): array
    {
        [$stem, $extension] = self::split($name);
        $contentType = strtolower($contentType);

        if (in_array($contentType, self::GENERIC, true) && self::mayBeLinked($name)) {
            return [$stem, $extension];
        }

        // One that says nothing (`application/octet-stream`) or nobody knows leaves the name as it is
        $known = $contentType === 'application/octet-stream' ? [] : MimeTypes::getDefault()->getExtensions($contentType);

        return $known === [] || in_array(strtolower(ltrim($extension, '.')), $known, true) ? [$stem, $extension] : [$name, '.'.$known[0]];
    }

    /**
     * @return array{string, string} the extension with its dot, or empty
     */
    private static function split(string $name): array
    {
        $dot = strrpos($name, '.');

        return $dot === false || $dot === 0 || strlen($name) - $dot > self::MAX_EXTENSION_BYTES
            ? [$name, '']
            : [substr($name, 0, $dot), substr($name, $dot)];
    }
}
