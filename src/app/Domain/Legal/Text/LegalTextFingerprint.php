<?php

declare(strict_types=1);

namespace App\Domain\Legal\Text;

use InvalidArgumentException;

/**
 * What a legal page shows, reduced to a fingerprint (core#1286): two texts that read the same, whatever the
 * way their HTML is laid out between blocks (line endings, indentation, runs of spaces), have the same one. A
 * space between two inline tags, an empty paragraph or a blank line is an edit like any other and changes it. A
 * version is written when the fingerprint changes.
 */
final class LegalTextFingerprint
{
    /** Tags that make a block (or a break): the white space around them shows nothing */
    private const string BLOCKS = 'p|div|h[1-6]|ul|ol|li|table|thead|tbody|tfoot|tr|td|th|blockquote|pre|hr|br|figure';

    /** Tags that show something with no words in them */
    private const string SHOWS_WITHOUT_WORDS = 'img|picture|svg|video|audio|iframe|embed|object';

    /**
     * The text as the comparison reads it.
     */
    public static function normalise(string $html): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $html);
        $text = self::replace('#\s++#u', ' ', $text);
        // Only around blocks: between two inline tags (`</strong> <a>`) the space is part of the text
        $text = self::replace('#\s*+(</?+(?:'.self::BLOCKS.')\b[^>]*+>)\s*+#i', '$1', $text);

        return trim($text);
    }

    /**
     * Whether there is nothing to read nor to look at: no text, or only tags with nothing in them, whichever they are
     * (the editor leaves empty paragraphs, headings and lists), blanks and characters nobody sees.
     */
    public static function blank(string $html): bool
    {
        if (preg_match('#<(?:'.self::SHOWS_WITHOUT_WORDS.')\b#i', $html) === 1) {
            return false;
        }

        $words = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return self::replace('#[\s\p{Z}\p{Cc}\p{Cf}]++#u', '', $words) === '';
    }

    /**
     * Of what the page shows and whether it is published, keyed: without a key anybody who reads the table could
     * check a guessed text against it. The key is the site's own, so the same text has another fingerprint on every
     * installation. Covering a datum in a version empties it.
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
