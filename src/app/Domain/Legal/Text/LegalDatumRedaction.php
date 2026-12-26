<?php

declare(strict_types=1);

namespace App\Domain\Legal\Text;

use App\Domain\Legal\Enums\LegalRedactionRefusal;
use App\Domain\Legal\Exceptions\LegalRedactionRefusedException;

/**
 * Covers a datum (an address, an email, a name) in the HTML of a legal text, wherever it is written (core#1286).
 *
 * It works on what the text says, not on the bytes: the datum is found split by inline tags (`<strong>ana</strong>@…`),
 * written as entities (`ana&#64;…`) or with a non-breaking space, and it is replaced only in text and in the attributes
 * that repeat it. A link that held it loses its address (never a broken `mailto:` stays), a title or an alt text gets
 * the mark, and anything else (an image source, a data attribute, a tag name) is refused, as is a datum that would
 * break a label `{{like_this}}`. Nothing is guessed: when the result still holds the datum, the text is left alone and
 * the caller is told.
 */
final class LegalDatumRedaction
{
    public const string MARK = '[dato retirado]';

    public const int MIN_LENGTH = 3;

    public const int MAX_LENGTH = 200;

    /** Tags that do not split a sentence: a datum may run through them */
    private const array INLINE_TAGS = ['a', 'abbr', 'b', 'strong', 'em', 'i', 'u', 's', 'span', 'small', 'sub', 'sup', 'mark', 'code', 'del', 'ins', 'cite', 'q', 'font', 'label'];

    /** Attributes whose value is a link: the link goes, the text stays */
    private const array LINK_ATTRIBUTES = ['href'];

    /** Attributes whose value is text people read: the datum is replaced by the mark */
    private const array TEXT_ATTRIBUTES = ['title', 'alt', 'aria-label'];

    private const string TAG = '#<!--.*?-->|<![^>]*>|<\/?[A-Za-z][^\s/>]*(?:\s+[^\s=/>]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+))?)*\s*\/?>#s';

    /**
     * How many times the text says it: in what is read and in the attributes that repeat it.
     */
    public static function count(string $html, string $datum): int
    {
        $needle = self::needle($datum);

        if ($needle === null) {
            return 0;
        }

        if (! mb_check_encoding($html, 'UTF-8')) {
            return self::residue($html, $needle) ? 1 : 0;
        }

        $parsed = self::parse($html);
        $found = count(self::matches($parsed, $needle)) + self::attributeHits($parsed, $needle);

        // Written where nobody reads it (a comment, a script, a tag, an encoded address) it still counts as one
        return $found > 0 ? $found : (self::residue($html, $needle) ? 1 : 0);
    }

    /**
     * The text with the datum covered.
     *
     * @throws LegalRedactionRefusedException when the datum is not there or cannot be covered without breaking the text
     */
    public static function cover(string $html, string $datum): string
    {
        $needle = self::validated($datum);

        if (! mb_check_encoding($html, 'UTF-8')) {
            throw LegalRedactionRefusedException::because(self::residue($html, $needle) ? LegalRedactionRefusal::UnsafePlace : LegalRedactionRefusal::NotFound);
        }

        if (self::count($html, $datum) === 0) {
            throw LegalRedactionRefusedException::because(LegalRedactionRefusal::NotFound);
        }

        $parsed = self::parse($html);
        $matches = self::matches($parsed, $needle);

        if (self::touchesALabel($parsed, $matches)) {
            throw LegalRedactionRefusedException::because(LegalRedactionRefusal::UnsafePlace);
        }

        $result = self::rebuild($parsed, $needle, $matches);

        // Nothing may be left: neither read, nor in an attribute, nor written anywhere else in the text, in any case or
        // encoding: what cannot be covered safely stops the whole thing
        if (self::count($result, $datum) > 0) {
            throw LegalRedactionRefusedException::because(LegalRedactionRefusal::UnsafePlace);
        }

        return $result;
    }

    /**
     * Whether the datum can be asked for: a trimmed text of a sensible length.
     */
    public static function validated(string $datum): string
    {
        $needle = self::needle($datum);

        if ($needle === null) {
            throw LegalRedactionRefusedException::because(LegalRedactionRefusal::TooShort);
        }

        if (mb_strlen($needle) > self::MAX_LENGTH) {
            throw LegalRedactionRefusedException::because(LegalRedactionRefusal::TooLong);
        }

        return $needle;
    }

    private static function needle(string $datum): ?string
    {
        $needle = trim(str_replace("\u{00A0}", ' ', $datum));

        if (! mb_check_encoding($needle, 'UTF-8') || mb_strlen($needle) < self::MIN_LENGTH || preg_match('/[\r\n\x00]/', $needle) === 1) {
            return null;
        }

        return $needle;
    }

    /**
     * @return list<array{type: string, raw: string, chars: list<array{char: string, from: int, to: int}>, tag: string, raw_element: bool}>
     */
    private static function parse(string $html): array
    {
        $parts = preg_split(self::TAG, $html) ?: [$html];
        preg_match_all(self::TAG, $html, $tags);

        $segments = [];
        $inRawElement = false;

        foreach ($parts as $index => $text) {
            if ($text !== '') {
                $segments[] = ['type' => 'text', 'raw' => $text, 'chars' => $inRawElement ? [] : self::characters($text), 'tag' => '', 'raw_element' => $inRawElement];
            }

            $tag = $tags[0][$index] ?? null;

            if ($tag === null) {
                continue;
            }

            $isComment = str_starts_with($tag, '<!--');
            $name = $isComment ? '' : strtolower((string) preg_replace('#^</?([A-Za-z][^\s/>]*).*$#s', '$1', $tag));

            if (in_array($name, ['script', 'style'], true)) {
                $inRawElement = ! str_starts_with($tag, '</');
            }

            $segments[] = ['type' => $isComment ? 'comment' : 'tag', 'raw' => $tag, 'chars' => [], 'tag' => $name, 'raw_element' => false];
        }

        return $segments;
    }

    /**
     * The characters of a text as people read them, each with the bytes it takes in the text.
     *
     * @return list<array{char: string, from: int, to: int}>
     */
    private static function characters(string $text): array
    {
        $chars = [];
        $length = strlen($text);
        $position = 0;

        while ($position < $length) {
            if ($text[$position] === '&' && preg_match('/\G&(#[0-9]{1,7}|#[xX][0-9A-Fa-f]{1,6}|[A-Za-z][A-Za-z0-9]{1,31});/', $text, $entity, 0, $position) === 1) {
                $decoded = html_entity_decode($entity[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');

                if ($decoded !== $entity[0] && mb_strlen($decoded) === 1) {
                    $chars[] = ['char' => $decoded === "\u{00A0}" ? ' ' : $decoded, 'from' => $position, 'to' => $position + strlen($entity[0])];
                    $position += strlen($entity[0]);

                    continue;
                }
            }

            preg_match('/\G./us', $text, $character, 0, $position);
            $width = strlen($character[0] ?? $text[$position]);
            $char = $character[0] ?? $text[$position];
            $chars[] = ['char' => $char === "\u{00A0}" ? ' ' : $char, 'from' => $position, 'to' => $position + $width];
            $position += $width;
        }

        return $chars;
    }

    /**
     * What is read, in one string, with the place of each character: tags that split a sentence break the string
     * with a character no datum has.
     *
     * @param  list<array{type: string, raw: string, chars: list<array{char: string, from: int, to: int}>, tag: string, raw_element: bool}>  $parsed
     * @return array{text: string, places: list<array{segment: int, from: int, to: int}|null>}
     */
    private static function stream(array $parsed): array
    {
        $text = '';
        $places = [];

        foreach ($parsed as $index => $segment) {
            if ($segment['type'] === 'text') {
                foreach ($segment['chars'] as $char) {
                    $text .= $char['char'];
                    $places[] = ['segment' => $index, 'from' => $char['from'], 'to' => $char['to']];
                }

                continue;
            }

            if ($segment['type'] === 'tag' && ! in_array($segment['tag'], self::INLINE_TAGS, true)) {
                $text .= "\u{0001}";
                $places[] = null;
            }
        }

        return ['text' => $text, 'places' => $places];
    }

    /**
     * @param  list<array{type: string, raw: string, chars: list<array{char: string, from: int, to: int}>, tag: string, raw_element: bool}>  $parsed
     * @return list<array{start: int, end: int}> in characters of the stream
     */
    private static function matches(array $parsed, string $needle): array
    {
        $stream = self::stream($parsed)['text'];
        $found = [];
        $length = mb_strlen($needle);
        $offset = 0;

        while (($at = mb_stripos($stream, $needle, $offset)) !== false) {
            $found[] = ['start' => $at, 'end' => $at + $length];
            $offset = $at + $length;
        }

        return $found;
    }

    /**
     * Whether the datum is anywhere in the text as it is written, in any case: literally, as entities or as a
     * percent-encoded address. It finds what the parts that read the text do not (a comment, a script, a tag).
     */
    private static function residue(string $html, string $needle): bool
    {
        // As written, with its entities decoded and percent- or form-decoded (`%40`, `+`), in either order
        $variants = [
            $html,
            rawurldecode($html),
            urldecode($html),
            self::decoded($html),
            self::decoded(rawurldecode($html)),
            self::decoded(urldecode($html)),
            rawurldecode(self::decoded($html)),
            urldecode(self::decoded($html)),
        ];

        return array_any($variants, fn (string $variant): bool => self::contains($variant, $needle));
    }

    private static function contains(string $text, string $needle): bool
    {
        return mb_check_encoding($text, 'UTF-8') ? mb_stripos($text, $needle) !== false : stripos($text, $needle) !== false;
    }

    /**
     * @param  list<array{type: string, raw: string, chars: list<array{char: string, from: int, to: int}>, tag: string, raw_element: bool}>  $parsed
     */
    private static function attributeHits(array $parsed, string $needle): int
    {
        $hits = 0;

        foreach ($parsed as $segment) {
            if ($segment['type'] !== 'tag' || str_starts_with($segment['raw'], '</')) {
                continue;
            }

            foreach (self::attributes($segment['raw']) as $attribute) {
                $hits += self::occurrencesIn($attribute['value'], $needle);
            }
        }

        return $hits;
    }

    /**
     * @return list<array{name: string, value: string, raw: string}>
     */
    private static function attributes(string $tag): array
    {
        if (preg_match_all('/\s+([^\s=\/>]+)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s"\'>]+))?/', (string) preg_replace('#^<[A-Za-z][^\s/>]*#', '', $tag), $found, PREG_SET_ORDER) === 0) {
            return [];
        }

        $attributes = [];

        foreach ($found as $match) {
            $value = $match[2] ?? '';
            $attributes[] = ['name' => strtolower($match[1]), 'value' => trim($value, '"\''), 'raw' => $match[0]];
        }

        return $attributes;
    }

    /**
     * How many times an attribute value says it, in any case, as written or percent-encoded.
     */
    private static function occurrencesIn(string $value, string $needle): int
    {
        $decoded = self::decoded($value);

        // As written, percent-encoded (`%40`) and as a form encodes it, where `+` is a space (`?q=Calle+Mayor`)
        return max(
            mb_substr_count(mb_strtolower($decoded), mb_strtolower($needle)),
            mb_substr_count(mb_strtolower(rawurldecode($decoded)), mb_strtolower($needle)),
            mb_substr_count(mb_strtolower(urldecode($decoded)), mb_strtolower($needle)),
        );
    }

    private static function decoded(string $value): string
    {
        return str_replace("\u{00A0}", ' ', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * @param  list<array{type: string, raw: string, chars: list<array{char: string, from: int, to: int}>, tag: string, raw_element: bool}>  $parsed
     * @param  list<array{start: int, end: int}>  $matches
     */
    private static function touchesALabel(array $parsed, array $matches): bool
    {
        if ($matches === []) {
            return false;
        }

        $text = self::stream($parsed)['text'];

        if (preg_match_all('/\{\{[^{}]*\}\}/u', $text, $labels, PREG_OFFSET_CAPTURE) === 0) {
            return false;
        }

        foreach ($labels[0] as [$label, $byte]) {
            $start = mb_strlen(substr($text, 0, (int) $byte));
            $end = $start + mb_strlen($label);

            foreach ($matches as $match) {
                if ($match['start'] < $end && $match['end'] > $start) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<array{type: string, raw: string, chars: list<array{char: string, from: int, to: int}>, tag: string, raw_element: bool}>  $parsed
     * @param  list<array{start: int, end: int}>  $matches
     */
    private static function rebuild(array $parsed, string $needle, array $matches): string
    {
        $places = self::stream($parsed)['places'];

        // What to cut from each text, in bytes, and where the mark goes (the first piece of each match)
        $cuts = [];

        foreach ($matches as $match) {
            $markPlaced = false;

            for ($at = $match['start']; $at < $match['end']; $at++) {
                $place = $places[$at] ?? null;

                if ($place === null) {
                    throw LegalRedactionRefusedException::because(LegalRedactionRefusal::UnsafePlace);
                }

                $cuts[$place['segment']][] = ['from' => $place['from'], 'to' => $place['to'], 'mark' => ! $markPlaced];
                $markPlaced = true;
            }
        }

        $result = '';

        foreach ($parsed as $index => $segment) {
            if ($segment['type'] === 'text') {
                $result .= self::cut($segment['raw'], $cuts[$index] ?? []);

                continue;
            }

            $result .= match (true) {
                $segment['type'] === 'comment' => (string) preg_replace('/'.preg_quote($needle, '/').'/iu', self::MARK, $segment['raw']),
                $segment['type'] === 'tag' && ! str_starts_with($segment['raw'], '</') => self::cleanTag($segment['raw'], $needle),
                default => $segment['raw'],
            };
        }

        return $result;
    }

    /**
     * @param  list<array{from: int, to: int, mark: bool}>  $cuts
     */
    private static function cut(string $text, array $cuts): string
    {
        if ($cuts === []) {
            return $text;
        }

        usort($cuts, static fn (array $a, array $b): int => $a['from'] <=> $b['from']);

        $result = '';
        $position = 0;

        foreach ($cuts as $cut) {
            $result .= substr($text, $position, $cut['from'] - $position);

            if ($cut['mark']) {
                $result .= self::MARK;
            }

            $position = $cut['to'];
        }

        return $result.substr($text, $position);
    }

    private static function cleanTag(string $tag, string $needle): string
    {
        foreach (self::attributes($tag) as $attribute) {
            $decoded = self::decoded($attribute['value']);

            if (self::occurrencesIn($attribute['value'], $needle) === 0) {
                continue;
            }

            if (in_array($attribute['name'], self::LINK_ATTRIBUTES, true)) {
                $tag = str_replace($attribute['raw'], '', $tag);
            } elseif (in_array($attribute['name'], self::TEXT_ATTRIBUTES, true)) {
                $tag = str_replace($attribute['raw'], ' '.$attribute['name'].'="'.htmlspecialchars((string) preg_replace('/'.preg_quote($needle, '/').'/iu', self::MARK, $decoded), ENT_QUOTES | ENT_HTML5, 'UTF-8').'"', $tag);
            } else {
                throw LegalRedactionRefusedException::because(LegalRedactionRefusal::UnsafePlace);
            }
        }

        return $tag;
    }
}
