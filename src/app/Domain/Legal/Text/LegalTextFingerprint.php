<?php

declare(strict_types=1);

namespace App\Domain\Legal\Text;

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
        $text = (string) preg_replace('#<p\b[^>]*>(?:\s|&nbsp;|<br\s*/?>)*</p>#i', '', $text);
        $text = (string) preg_replace('#>\s+<#', '><', $text);
        $text = (string) preg_replace('#\s+#u', ' ', $text);

        return trim($text);
    }

    public static function blank(string $html): bool
    {
        return self::normalise($html) === '';
    }

    /**
     * Of what the page shows and whether it is published.
     */
    public static function of(string $rendered, bool $published): string
    {
        return hash('sha256', self::normalise($rendered)."\n".($published ? '1' : '0'));
    }
}
