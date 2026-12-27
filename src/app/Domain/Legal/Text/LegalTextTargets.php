<?php

declare(strict_types=1);

namespace App\Domain\Legal\Text;

/**
 * What a legal text shows or leads to that no word tells: the addresses of its links, images and embedded content, in
 * the order they come. Two texts with the same words and another list here are not the same text (core#1307).
 */
final class LegalTextTargets
{
    private const string PATTERN = '#<(a|img|iframe|video|audio|source|embed|object)\b[^>]*?\s(?:href|src|data)\s*=\s*(["\'])(.*?)\2#is';

    /**
     * @return list<string> each with its tag, since a link to an image is not the image
     */
    public static function of(string $html): array
    {
        preg_match_all(self::PATTERN, $html, $found, PREG_SET_ORDER);

        return array_map(
            static fn (array $match): string => strtolower($match[1]).' '.html_entity_decode(trim($match[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            $found,
        );
    }
}
