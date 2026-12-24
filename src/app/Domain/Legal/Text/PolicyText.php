<?php

declare(strict_types=1);

namespace App\Domain\Legal\Text;

use App\Domain\Legal\Enums\RetentionLabel;
use App\Domain\Legal\Exceptions\InvalidPolicyPieceException;
use App\Domain\SiteBlocks\LinkTargetRule;

/**
 * What a module may write in a piece of the privacy policy (core#1278). Phrases are plain text. Longer
 * texts allow inline `<strong>`, `<em>` and `<a href>` (https or a path of the site, as LinkTargetRule
 * reads them, with no gap in the address) and a closed list of gaps the core fills in: the retention
 * labels (`{{plazo_socios}}`, filled in when the page is shown), `{{apartado_plazos}}` (the number of the
 * section on retention, which the core numbers) and, in the data of a use only, `{{anunciado}}` (what is
 * announced on other platforms).
 * A text is one line, valid UTF-8, with no control, zero-width or direction characters, no HTML entity
 * (write the character: `D&D`, `a?b&c=d` in an address) and no reference to a section by its number.
 * It is not a translation key that was never translated. The text that is kept is the text trimmed.
 */
final class PolicyText
{
    public const string SECTION_OF_RETENTION = '{{apartado_plazos}}';

    public const string ANNOUNCED = '{{anunciado}}';

    /** The opening of a link: only an href, whose value is read apart */
    private const string LINK_OPENING = '#^<a href="([^"<>]*)">$#iD';

    /** Control characters, zero-width ones and the bidirectional marks that make text read other than it is */
    private const string FORBIDDEN_CHARACTERS = '/[\x00-\x1F\x7F\x{0080}-\x{009F}\x{00AD}\x{200B}-\x{200F}\x{2028}-\x{202E}\x{2060}-\x{2069}\x{061C}\x{FEFF}]/u';

    /**
     * A phrase with no markup at all.
     */
    public static function plain(string $text, int $maxLength, string $what): string
    {
        $text = self::checked($text, $maxLength, $what);

        if ($text !== strip_tags($text) || str_contains($text, '{{') || str_contains($text, '<') || str_contains($text, '>')) {
            throw new InvalidPolicyPieceException($what.' is plain text: no markup or gaps.');
        }

        return $text;
    }

    /**
     * A phrase for a gap of a sentence of the core: plain, in lower case at the start, with no full stop at
     * the end and no semicolon.
     */
    public static function phrase(string $text, int $maxLength, string $what): string
    {
        $text = self::plain($text, $maxLength, $what);
        $first = mb_substr($text, 0, 1);

        if (mb_strtolower($first) !== $first || str_ends_with($text, '.') || str_contains($text, ';')) {
            throw new InvalidPolicyPieceException($what.' is a phrase in lower case, with no full stop at the end and no semicolon.');
        }

        return $text;
    }

    /**
     * A text with inline markup and the gaps of the core. With `$sentence`, it starts with a capital and
     * ends with a full stop.
     */
    public static function inline(string $text, int $maxLength, string $what, bool $sentence = false, bool $allowAnnounced = false): string
    {
        $text = self::checked($text, $maxLength, $what);

        self::checkTags($text, $what);

        $gaps = self::gaps();

        // What is announced is read in the data of a use and nowhere else
        if (! $allowAnnounced) {
            $gaps = array_values(array_diff($gaps, [self::ANNOUNCED]));
        }

        $rest = str_replace($gaps, '', $text);

        if (str_contains($rest, '{{') || str_contains($rest, '}}')) {
            throw new InvalidPolicyPieceException($what.' holds a gap that the core does not fill in.');
        }

        // «apartado 7», «sección 7», «section 7»: not «el apartado 1 del artículo 6 del RGPD»
        if (preg_match('/\b(?:apartados?|secci[oó]n(?:es)?|sections?)\s+\d++(?!\s*(?:del?\s+(?:art[íi]culo|art\.)|of\s+article))/iu', $text) === 1) {
            throw new InvalidPolicyPieceException($what.' names a section by its number: the core numbers them (use '.self::SECTION_OF_RETENTION.' for the one on retention).');
        }

        if ($sentence) {
            self::checkSentence($text, $what);
        }

        return $text;
    }

    /**
     * Every gap a text may hold.
     *
     * @return list<string>
     */
    public static function gaps(): array
    {
        return [
            ...array_map(static fn (RetentionLabel $label): string => $label->token(), RetentionLabel::cases()),
            self::SECTION_OF_RETENTION,
            self::ANNOUNCED,
        ];
    }

    private static function checked(string $text, int $maxLength, string $what): string
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            throw new InvalidPolicyPieceException($what.' is not valid UTF-8.');
        }

        $text = trim($text);

        if ($text === '' || mb_strlen($text) > $maxLength) {
            throw new InvalidPolicyPieceException($what.' needs text of at most '.$maxLength.' characters.');
        }

        // false is a failure of the pattern on this text: never taken as «nothing found»
        if (preg_match(self::FORBIDDEN_CHARACTERS, $text) !== 0) {
            throw new InvalidPolicyPieceException($what.' holds line breaks, control, zero-width or direction characters.');
        }

        if (preg_match('/&(?:#\d+|#x[0-9a-f]+|[a-z][a-z0-9]*);/i', $text) === 1) {
            throw new InvalidPolicyPieceException($what.' holds an HTML entity: write the character.');
        }

        // What __() answers when a translation is missing
        if (preg_match('/^[a-z0-9_-]+::[a-z0-9_.-]+$/i', $text) === 1 || preg_match('/^[a-z0-9_-]+(?:\.[a-z0-9_-]+)+$/', $text) === 1) {
            throw new InvalidPolicyPieceException($what.' looks like a translation key nobody translated.');
        }

        return $text;
    }

    private static function checkTags(string $text, string $what): void
    {
        // A stray `<` is a token of its own, so a tag never swallows what comes after it
        preg_match_all('/<[^<>]*>|<|>/', $text, $found);
        $open = [];

        foreach ($found[0] as $tag) {
            $lower = strtolower($tag);

            if ($lower === '<strong>' || $lower === '<em>') {
                $open[] = trim($lower, '<>');
            } elseif (preg_match(self::LINK_OPENING, $tag, $link) === 1) {
                if (in_array('a', $open, true) || str_contains($link[1], '{{') || LinkTargetRule::normalize(html_entity_decode($link[1])) === null) {
                    throw new InvalidPolicyPieceException($what.' has a link that is nested, holds a gap or does not go to https or to a path of the site.');
                }

                $open[] = 'a';
            } elseif (in_array($lower, ['</strong>', '</em>', '</a>'], true)) {
                if (array_pop($open) !== trim($lower, '</>')) {
                    throw new InvalidPolicyPieceException($what.' closes a tag that is not the one open.');
                }
            } else {
                throw new InvalidPolicyPieceException($what.' allows only strong, em and links to https or to a path of the site.');
            }
        }

        if ($open !== []) {
            throw new InvalidPolicyPieceException($what.' has a tag that is not closed.');
        }
    }

    private static function checkSentence(string $text, string $what): void
    {
        $visible = trim(strip_tags($text));
        $first = mb_substr($visible, 0, 1);

        if ($first === '' || (mb_strtolower($first) === $first && mb_strtoupper($first) !== $first)) {
            throw new InvalidPolicyPieceException($what.' starts with a capital letter.');
        }

        if (! str_ends_with($visible, '.')) {
            throw new InvalidPolicyPieceException($what.' ends with a full stop.');
        }
    }
}
