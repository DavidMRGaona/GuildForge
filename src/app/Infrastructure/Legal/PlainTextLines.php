<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal;

/**
 * An HTML text as plain lines, to compare two legal texts without ever running either (core#1061).
 * Block ends and line breaks become line breaks, every tag is dropped (links and formatting do not
 * survive, which is what lets the comparison say «only formatting differs») and entities are decoded.
 */
final class PlainTextLines
{
    /**
     * @return list<string>
     */
    public static function from(string $html): array
    {
        $text = preg_replace('~<\s*br\s*/?\s*>|<\s*/\s*(p|li|h[1-6]|div|tr|ul|ol|blockquote)\s*>~i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[\p{Cc}\p{Cf}]+/u', "\n", str_replace("\r", "\n", $text)) ?? $text;

        $lines = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim(preg_replace('/\s+/u', ' ', $line) ?? $line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }
}
