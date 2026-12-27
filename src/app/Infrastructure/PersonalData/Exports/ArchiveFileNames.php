<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Exports;

use Normalizer;

/**
 * Names for the files of a folder of the ZIP (core#1155). Somebody wrote them, on any system: no path, no
 * hidden or misleading character, nothing a system refuses, and no two alike, since some take capitals
 * for the same.
 */
final class ArchiveFileNames
{
    /** With room for the folder and a number, whatever system unpacks it */
    private const int MAX_BYTES = 150;

    private const int MAX_EXTENSION_BYTES = 12;

    private const string UNNAMED = 'archivo';

    /** @var array<string, int> how many times each name, in lower case, was given */
    private array $given = [];

    public static function safe(#[\SensitiveParameter] string $name): string
    {
        $name = mb_scrub($name, 'UTF-8');
        $name = Normalizer::normalize($name, Normalizer::FORM_C) ?: $name;
        // Some browsers send the whole path. Then controls, and what turns the text around
        $name = (string) preg_replace(['#^.*[/\\\\]#su', '/\p{C}+/u', '/[<>:"|?*]+/u', '/\s+/u'], ['', '', '-', ' '], $name);
        [$stem, $extension] = self::split(trim($name, ' .'));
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
    public function next(#[\SensitiveParameter] string $name): string
    {
        $safe = self::safe($name);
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
