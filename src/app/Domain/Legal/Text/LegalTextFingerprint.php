<?php

declare(strict_types=1);

namespace App\Domain\Legal\Text;

use InvalidArgumentException;

/**
 * What a legal page shows, reduced to a fingerprint (core#1286): two texts that read the same, whatever the
 * editor did to their HTML (spaces between tags, empty paragraphs, line endings), have the same one. A version is
 * written when the fingerprint changes, and never because the editor wrote the same text another way.
 */
final class LegalTextFingerprint
{
    /**
     * The text as the comparison reads it.
     */
    public static function normalise(string $html): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $html);
        // An empty paragraph is no text: the editor writes one where there is nothing
        $text = self::replace('#<p\b[^>]*+>(?:\s++|&nbsp;|<br\s*+/?+>)*+</p>#i', '', $text);
        $text = self::replace('#>\s++<#', '><', $text);
        $text = self::replace('#\s++#u', ' ', $text);

        return trim($text);
    }

    public static function blank(string $html): bool
    {
        return self::normalise($html) === '';
    }

    /**
     * Of what the page shows and whether it is published, keyed: the fingerprint stays in a version when a datum
     * of it is covered later, and without a key it would let anybody who reads the table check a guessed value
     * against it. The key is the site's own, so the same text has another fingerprint on every installation.
     */
    public static function of(string $rendered, bool $published, string $key): string
    {
        if ($key === '') {
            throw new InvalidArgumentException('A fingerprint needs a key.');
        }

        return hash_hmac('sha256', self::normalise($rendered)."\n".($published ? '1' : '0'), $key);
    }

    /**
     * A step that cannot run (bytes that are not UTF-8, the engine's limits) leaves the text as it was: turning it
     * into an empty one would make any text look blank, and two different texts look the same.
     */
    private static function replace(string $pattern, string $replacement, string $text): string
    {
        return preg_replace($pattern, $replacement, $text) ?? $text;
    }
}
