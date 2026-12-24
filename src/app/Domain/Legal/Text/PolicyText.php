<?php

declare(strict_types=1);

namespace App\Domain\Legal\Text;

use App\Domain\Legal\Enums\RetentionLabel;
use InvalidArgumentException;

/**
 * What a module may write in a piece of the privacy policy (core#1278). Short phrases are plain text.
 * Longer texts allow inline `<strong>`, `<em>` and `<a href>` (https or a path of the site) and the
 * retention labels (`{{plazo_socios}}`), which stay unresolved in what is stored and are filled in when
 * the page is shown. Anything else (another tag, an attribute, a `{{` that is not a label, control or
 * direction characters) refuses the text, so a piece never carries markup or a gap nobody fills.
 */
final class PolicyText
{
    /** What inline text may hold: the opening of a link to https or to a path of the site, and the closings */
    private const string LINK_OPENING = '#<a href="(?:https://[^"\s<>\\\\]+|/(?!/)[^"\s<>\\\\]*)">#i';

    /** Control characters and the bidirectional marks that make text read other than it is */
    private const string FORBIDDEN_CHARACTERS = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{061C}]/u';

    /**
     * A phrase with no markup at all.
     */
    public static function plain(string $text, int $maxLength, string $what): string
    {
        $text = self::checked($text, $maxLength, $what);

        if ($text !== strip_tags($text) || str_contains($text, '&') || str_contains($text, '{{')) {
            throw new InvalidArgumentException($what.' is plain text: no markup, entities or labels.');
        }

        return $text;
    }

    /**
     * A text with inline markup and retention labels.
     */
    public static function inline(string $text, int $maxLength, string $what): string
    {
        $text = self::checked($text, $maxLength, $what);

        $lower = strtolower($text);
        $bare = (string) preg_replace([self::LINK_OPENING, '#</(?:strong|em|a)>#i', '#<(?:strong|em)>#i'], '', $text);

        if (str_contains($bare, '<') || str_contains($bare, '>')) {
            throw new InvalidArgumentException($what.' allows only strong, em and links to https or to a path of the site.');
        }

        foreach (['strong', 'em'] as $tag) {
            if (substr_count($lower, '<'.$tag.'>') !== substr_count($lower, '</'.$tag.'>')) {
                throw new InvalidArgumentException($what.' has a '.$tag.' that is not closed.');
            }
        }

        if (preg_match_all(self::LINK_OPENING, $text) !== substr_count($lower, '</a>')) {
            throw new InvalidArgumentException($what.' has a link that is not closed.');
        }

        if (str_contains($text, '&')) {
            throw new InvalidArgumentException($what.' holds no HTML entities: write the character.');
        }

        $known = array_map(static fn (RetentionLabel $label): string => $label->token(), RetentionLabel::cases());
        $rest = str_replace($known, '', $text);

        if (str_contains($rest, '{{') || str_contains($rest, '}}')) {
            throw new InvalidArgumentException($what.' holds a gap that is not a retention label.');
        }

        return $text;
    }

    private static function checked(string $text, int $maxLength, string $what): string
    {
        $text = trim($text);

        if ($text === '' || mb_strlen($text) > $maxLength) {
            throw new InvalidArgumentException($what.' needs text of at most '.$maxLength.' characters.');
        }

        if (preg_match(self::FORBIDDEN_CHARACTERS, $text) === 1) {
            throw new InvalidArgumentException($what.' holds control or direction characters.');
        }

        return $text;
    }
}
