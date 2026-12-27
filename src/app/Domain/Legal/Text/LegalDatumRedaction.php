<?php

declare(strict_types=1);

namespace App\Domain\Legal\Text;

use App\Domain\Legal\Enums\LegalRedactionRefusal;
use App\Domain\Legal\Exceptions\LegalRedactionRefusedException;
use Normalizer;

/**
 * Covers a datum (an address, an email, a name) in the HTML of a legal text, wherever it is written (core#1286).
 *
 * It works on what the text says, not on the bytes: the datum is found split by inline tags (`<strong>ana</strong>@…`),
 * written as entities (`ana&#64;…`, with or without the final semicolon), with any kind of space (several in a row, a
 * line break, a non-breaking or a narrow one), with invisible characters in it (zero width, soft hyphen, `<wbr>`) or with
 * accents written as a letter and a mark. Both sides are compared folded that way: spaces as one, no invisibles, canonical
 * Unicode form, any case. When the datum is a number, a link that holds the same digits (with or without the country
 * prefix, whatever it writes around them) counts as holding it.
 *
 * It is replaced only in text and in the attributes that repeat it. A link that held it loses its address (never a broken
 * `mailto:` stays), a title or an alt text gets the mark, and anything else (an image source, a data attribute, a tag
 * name) is refused, as is a datum that would break a label `{{like_this}}`. Nothing is guessed: the check at the end is
 * the same comparison, and when the result still holds the datum the text is left alone and the caller is told.
 */
final class LegalDatumRedaction
{
    public const string MARK = '[dato retirado]';

    public const int MIN_LENGTH = 3;

    public const int MAX_LENGTH = 200;

    /** Tags that do not split a sentence: a datum may run through them */
    private const array INLINE_TAGS = ['wbr', 'a', 'abbr', 'b', 'strong', 'em', 'i', 'u', 's', 'span', 'small', 'sub', 'sup', 'mark', 'code', 'del', 'ins', 'cite', 'q', 'font', 'label'];

    /** Attributes whose value is a link: the link goes, the text stays */
    private const array LINK_ATTRIBUTES = ['href'];

    /** Attributes whose value is text people read: the datum is replaced by the mark */
    private const array TEXT_ATTRIBUTES = ['title', 'alt', 'aria-label'];

    private const string TAG = '#<!--.*?-->|<![^>]*>|<\/?[A-Za-z][^\s/>]*(?:\s+[^\s=/>]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+))?)*\s*\/?>#s';

    /** Digits a number needs to be told apart from any other number in a link */
    private const int MIN_DIGITS = 7;

    /** A number typed with its country prefix is also looked for without it only when what is left is a whole national number */
    private const int NATIONAL_DIGITS = 9;

    /** The most digits a phone number has, country code included */
    private const int PHONE_MAX_DIGITS = 15;

    /** What a datum made of letters, digits and these may be written with: dashes of any length, slashes, dots, brackets, a middle dot */
    private const string IDENTIFIER = '/^[\p{L}\p{N}\p{M}\s+().\-\x{2010}-\x{2015}\x{2212}\/\x{00B7}\x{2022}]+$/u';

    /** What may stand between the parts of a number, an identifier or a date written another way */
    private const array JOINERS = ['+', '(', ')', '.', '-', "\u{2010}", "\u{2011}", "\u{2012}", "\u{2013}", "\u{2014}", "\u{2015}", "\u{2212}", '/', "\u{00B7}", "\u{2022}"];

    /** Letters and digits with their marks: what is left of a text to know that a datum cannot be in it */
    private const string KEPT = '/[^\p{L}\p{N}\p{M}]+/u';

    /** What is never seen: zero width and joiners, the soft hyphen, direction marks, variation selectors, the byte order mark */
    private const string INVISIBLE = '/[\x{00AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180E}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{3164}\x{FE00}-\x{FE0F}\x{FEFF}\x{FFA0}\x{E0000}-\x{E007F}]/u';

    /** Every kind of space: ordinary, non-breaking, narrow, thin, ideographic, line breaks */
    private const string SPACE = '/[\s\p{Z}\x{0085}]/u';

    /**
     * How many times the text says it: in what is read and in the attributes that repeat it.
     */
    public static function count(string $html, string $datum): int
    {
        $needle = self::needle($datum);

        return $needle === null ? 0 : self::analyse($html, self::prepare($needle))['found'];
    }

    /**
     * Whether the text says it at all, told as soon as it is known.
     */
    public static function says(string $html, string $datum): bool
    {
        return self::count($html, $datum) > 0;
    }

    /**
     * What the text says about the datum: how many places, and what was read to know it.
     *
     * @param  array{raw: string, folded: string, reduced: string, digits: ?string, key: ?string}  $prepared
     * @return array{found: int, parsed: list<array{type: string, raw: string, chars: list<array{char: string, from: int, to: int}>, tag: string, raw_element: bool}>, items: list<array{char: string, place: array{segment: int, from: int, to: int, whole: bool}|null}>, matches: list<array{start: int, end: int}>}
     */
    private static function analyse(string $html, array $prepared, bool $prefilter = true): array
    {
        $none = ['found' => 0, 'parsed' => [], 'items' => [], 'matches' => []];

        if (! mb_check_encoding($html, 'UTF-8')) {
            return ['found' => self::residue($html, $prepared) ? 1 : 0] + $none;
        }

        // Most texts do not say it: that is known without reading them tag by tag
        if ($prefilter && ! self::mayContain($html, $prepared)) {
            return $none;
        }

        $parsed = self::parse($html);
        $items = self::stream($parsed)['items'];
        $matches = self::matchesIn($items, $prepared);
        $found = count($matches) + self::attributeHits($parsed, $prepared) + self::commentHits($parsed, $prepared);

        // Written where nobody reads it (a script, a tag, an encoded address) it still counts as one
        return ['found' => $found > 0 ? $found : (self::residue($html, $prepared) ? 1 : 0), 'parsed' => $parsed, 'items' => $items, 'matches' => $matches];
    }

    /**
     * A bit of text around the first places a text says the datum, to show before covering it, and how many of
     * all its places would cut a word (`que` in `porque`, `ana@x.es` in `mariana@x.es`). Only what is read counts.
     * The pieces are for the screen: they are never stored nor logged.
     *
     * @return array{snippets: list<array{before: string, match: string, after: string, cuts_word: bool}>, word_cuts: int}
     */
    public static function context(string $html, string $datum, int $limit = 3, int $radius = 40): array
    {
        $needle = self::needle($datum);

        if ($needle === null || ! mb_check_encoding($html, 'UTF-8')) {
            return ['snippets' => [], 'word_cuts' => 0];
        }

        $prepared = self::prepare($needle);

        if (! self::mayContain($html, $prepared)) {
            return ['snippets' => [], 'word_cuts' => 0];
        }

        $items = self::stream(self::parse($html))['items'];
        $matches = self::matchesIn($items, $prepared);
        $snippets = [];
        $cuts = 0;

        foreach ($matches as $number => $match) {
            $cutsWord = self::cutsAWord($items, $match);
            $cuts += $cutsWord ? 1 : 0;

            if ($number < $limit) {
                $snippets[] = [
                    'before' => ltrim(self::readable($items, max(0, $match['start'] - $radius), $match['start'] - 1)),
                    'match' => self::readable($items, $match['start'], $match['end']),
                    'after' => rtrim(self::readable($items, $match['end'] + 1, min(count($items) - 1, $match['end'] + $radius))),
                    'cuts_word' => $cutsWord,
                ];
            }
        }

        return ['snippets' => $snippets, 'word_cuts' => $cuts];
    }

    /**
     * The text with the datum covered.
     *
     * @throws LegalRedactionRefusedException when the datum is not there or cannot be covered without breaking the text
     */
    public static function cover(string $html, string $datum): string
    {
        $needle = self::validated($datum);
        $prepared = self::prepare($needle);

        if (! mb_check_encoding($html, 'UTF-8')) {
            throw LegalRedactionRefusedException::because(self::residue($html, $prepared) ? LegalRedactionRefusal::UnsafePlace : LegalRedactionRefusal::NotFound);
        }

        $analysis = self::analyse($html, $prepared);

        if ($analysis['found'] === 0) {
            throw LegalRedactionRefusedException::because(LegalRedactionRefusal::NotFound);
        }

        $parsed = $analysis['parsed'];
        $items = $analysis['items'];
        $matches = $analysis['matches'];

        if (self::touchesALabel($items, $matches)) {
            throw LegalRedactionRefusedException::because(LegalRedactionRefusal::UnsafePlace);
        }

        self::assertNotGlued($items, $matches, $prepared);

        $result = self::rebuild($parsed, $items, $prepared, $matches);

        // Nothing may be left: neither read, nor in an attribute, nor written anywhere else in the text, in any case or
        // encoding: what cannot be covered safely stops the whole thing. It is the same comparison that found it
        if (self::analyse($result, $prepared, prefilter: false)['found'] > 0) {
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
        $needle = trim((string) preg_replace(self::SPACE, ' ', $datum));

        if (! mb_check_encoding($needle, 'UTF-8') || mb_strlen($needle) < self::MIN_LENGTH || preg_match('/[\r\n\x00]/', $needle) === 1) {
            return null;
        }

        return $needle;
    }

    /**
     * What is compared: the datum folded, and its digits when it is a number.
     *
     * @return array{raw: string, folded: string, reduced: string, digits: ?string, key: ?string}
     */
    private static function prepare(string $needle): array
    {
        $folded = self::foldQuick($needle);
        $reduced = (string) preg_replace(self::KEPT, '', $folded);
        $key = null;
        $digits = null;

        // Seven digits or more written with nothing but the usual joiners: the same data may be written with others
        if (preg_match(self::IDENTIFIER, $needle) === 1 && preg_match_all('/\d/', $reduced) >= self::MIN_DIGITS) {
            $key = $reduced;

            // A phone: a number of nine to fifteen digits, with no slash unless it is typed with a plus or 00 (a date or a bank account is not one). Only a phone has a country prefix
            // and is looked for in links
            $digits = ctype_digit($reduced) && strlen($reduced) >= self::NATIONAL_DIGITS && strlen($reduced) <= self::PHONE_MAX_DIGITS && (! str_contains($needle, '/') || preg_match('/^[\s(]*(?:\+|00)/', $needle) === 1) ? $reduced : null;
        }

        return ['raw' => $needle, 'folded' => $folded, 'reduced' => $reduced, 'digits' => $digits, 'key' => $key];
    }

    /**
     * A text with its percent escapes decoded, and any byte that is not UTF-8 replaced: one bad escape (`%F1`) must not
     * make the rest unreadable.
     */
    private static function unescape(string $text): string
    {
        return mb_scrub(rawurldecode($text), 'UTF-8');
    }

    /**
     * The same as a form encodes it, where `+` is a space.
     */
    private static function unescapeForm(string $text): string
    {
        return mb_scrub(urldecode($text), 'UTF-8');
    }

    /**
     * A whole text folded to compare it: no invisible characters, every run of spaces as one, canonical Unicode
     * form and no difference of case.
     */
    private static function foldQuick(string $text): string
    {
        // A pattern that fails on a byte that is not UTF-8 would give an empty text, which says nothing
        $text = mb_scrub($text, 'UTF-8');
        $text = (string) preg_replace(self::INVISIBLE, '', $text);
        $text = (string) preg_replace('/(?:[\s\p{Z}\x{0085}])+/u', ' ', $text);

        if (class_exists(Normalizer::class)) {
            $text = Normalizer::normalize($text, Normalizer::FORM_D) ?: $text;
        }

        return mb_convert_case($text, MB_CASE_FOLD);
    }

    /**
     * Whether a text can say the datum at all, told without reading it tag by tag: with only letters, digits and
     * marks kept, as it reads, as it is written (attributes, comments) and percent-decoded. It can say yes when
     * the text does not (the full comparison decides) but never says no when it does.
     *
     * @param  array{raw: string, folded: string, reduced: string, digits: ?string, key: ?string}  $needle
     */
    private static function mayContain(string $html, array $needle): bool
    {
        if ($needle['reduced'] === '') {
            return true;
        }

        $written = self::entities($html);
        $encoded = strpbrk($written, '%+') !== false;
        $variants = [self::entities((string) preg_replace(self::TAG, ' ', $html)), $written];

        if ($encoded) {
            $variants[] = self::unescape($written);
            $variants[] = self::unescapeForm($written);
        }

        foreach ($variants as $variant) {
            if (str_contains((string) preg_replace(self::KEPT, '', self::foldQuick($variant)), $needle['reduced'])) {
                return true;
            }
        }

        if ($needle['digits'] === null) {
            return false;
        }

        $length = strlen($needle['digits']);

        foreach ($encoded ? [$written, self::unescape($written), self::unescapeForm($written)] : [$written] as $variant) {
            $digits = (string) preg_replace('/\D+/', '', $variant);

            for ($at = 0; $at + self::MIN_DIGITS <= $length; $at++) {
                if (str_contains($digits, substr($needle['digits'], $at, self::MIN_DIGITS))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The entities of a text decoded the way a browser does: numeric ones with or without the final semicolon, the
     * oldest named ones without it too.
     */
    private static function entities(string $text): string
    {
        if (! str_contains($text, '&')) {
            return $text;
        }

        $text = (string) preg_replace('/&(#[0-9]{1,7})(?![0-9;])/', '&$1;', $text);
        $text = (string) preg_replace('/&(#[xX][0-9A-Fa-f]{1,6})(?![0-9A-Fa-f;])/', '&$1;', $text);
        $text = (string) preg_replace('/&(amp|lt|gt|quot|nbsp)(?![;])/', '&$1;', $text);

        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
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
     * The characters of a text as people read them (entities decoded, with or without the final semicolon), each with
     * the bytes it takes in the text.
     *
     * @return list<array{char: string, from: int, to: int}>
     */
    private static function characters(string $text, bool $decode = true): array
    {
        if (preg_match_all('/&(?:#[0-9]{1,7};?|#[xX][0-9A-Fa-f]{1,6};?|[A-Za-z][A-Za-z0-9]{1,31};|(?:amp|lt|gt|quot|nbsp))|./us', $text, $tokens, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }

        $chars = [];

        foreach ($tokens[0] as [$token, $at]) {
            $char = $token;

            if ($decode && strlen($token) > 1 && $token[0] === '&') {
                $entity = str_ends_with($token, ';') ? $token : $token.';';
                $decoded = html_entity_decode($entity, ENT_QUOTES | ENT_HTML5, 'UTF-8');

                if ($decoded !== $entity && mb_strlen($decoded) === 1) {
                    $char = $decoded;
                }
            }

            $chars[] = ['char' => $char, 'from' => $at, 'to' => $at + strlen($token)];
        }

        return $chars;
    }

    /**
     * What is read, one item for each character, with the place of each: tags that split a sentence break it with an
     * item no datum has, a line break counts as a space, and tags that do not split it (a link, an emphasis, a place
     * to break a word) are not there.
     *
     * @param  list<array{type: string, raw: string, chars: list<array{char: string, from: int, to: int}>, tag: string, raw_element: bool}>  $parsed
     * @return array{items: list<array{char: string, place: array{segment: int, from: int, to: int, whole: bool}|null}>}
     */
    private static function stream(array $parsed): array
    {
        $items = [];

        foreach ($parsed as $index => $segment) {
            if ($segment['type'] === 'text') {
                foreach ($segment['chars'] as $char) {
                    $items[] = ['char' => $char['char'], 'place' => ['segment' => $index, 'from' => $char['from'], 'to' => $char['to'], 'whole' => false]];
                }

                continue;
            }

            if ($segment['type'] !== 'tag' || str_starts_with($segment['raw'], '</')) {
                continue;
            }

            if ($segment['tag'] === 'br') {
                $items[] = ['char' => ' ', 'place' => ['segment' => $index, 'from' => 0, 'to' => strlen($segment['raw']), 'whole' => true]];
            } elseif (! in_array($segment['tag'], self::INLINE_TAGS, true)) {
                $items[] = ['char' => "\u{0001}", 'place' => null];
            }
        }

        return ['items' => $items];
    }

    /**
     * The items folded to compare them: invisible ones gone, every run of spaces as one, canonical form, no case.
     * Each folded character says which items it came from.
     *
     * @param  list<array{char: string, place: mixed}>  $items
     * @return array{text: string, from: list<int>, to: list<int>}
     */
    private static function fold(array $items): array
    {
        $text = '';
        $from = [];
        $to = [];
        $space = null;
        $normalise = class_exists(Normalizer::class);

        foreach ($items as $index => $item) {
            $char = $item['char'];

            if ($char === "\u{0001}") {
                self::flushSpace($text, $from, $to, $space);
                $text .= $char;
                $from[] = $index;
                $to[] = $index;

                continue;
            }

            $ascii = strlen($char) === 1;

            // Most characters are plain ASCII: told without a pattern
            if ($ascii && $char > ' ' && $char < "\x7F") {
                self::flushSpace($text, $from, $to, $space);
                $text .= strtolower($char);
                $from[] = $index;
                $to[] = $index;

                continue;
            }

            if (preg_match(self::SPACE, $char) === 1) {
                $space = $space === null ? [$index, $index] : [$space[0], $index];

                continue;
            }

            if (preg_match(self::INVISIBLE, $char) === 1) {
                if ($space !== null) {
                    $space[1] = $index;
                }

                continue;
            }

            self::flushSpace($text, $from, $to, $space);

            if ($ascii) {
                $text .= strtolower($char);
                $from[] = $index;
                $to[] = $index;

                continue;
            }

            $folded = mb_convert_case($normalise ? (Normalizer::normalize($char, Normalizer::FORM_D) ?: $char) : $char, MB_CASE_FOLD);

            foreach (preg_split('//u', $folded, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $piece) {
                $text .= $piece;
                $from[] = $index;
                $to[] = $index;
            }
        }

        self::flushSpace($text, $from, $to, $space);

        return ['text' => $text, 'from' => $from, 'to' => $to];
    }

    /**
     * Writes the space that was waiting, if one was, covering the items it came from.
     *
     * @param  list<int>  $from
     * @param  list<int>  $to
     * @param  array{0: int, 1: int}|null  $space
     *
     * @param-out null $space
     */
    private static function flushSpace(string &$text, array &$from, array &$to, ?array &$space): void
    {
        if ($space === null) {
            return;
        }

        $text .= ' ';
        $from[] = $space[0];
        $to[] = $space[1];
        $space = null;
    }

    /**
     * @param  list<array{char: string, place: mixed}>  $items
     * @param  array{raw: string, folded: string, reduced: string, digits: ?string, key: ?string}  $needle
     * @return list<array{start: int, end: int}> the first and the last item of each place, in items
     */
    private static function matchesIn(array $items, array $needle): array
    {
        $folded = self::fold($items);
        $found = [];
        $length = mb_strlen($needle['folded']);
        $offset = 0;

        while (($at = mb_strpos($folded['text'], $needle['folded'], $offset)) !== false) {
            $end = $at + $length;
            $offset = $end;

            // It ends before a mark that goes with the letter before it: it is another letter (`i` in `í`)
            if (preg_match('/^\p{M}/u', mb_substr($folded['text'], $end, 1)) === 1) {
                continue;
            }

            $found[] = ['start' => $folded['from'][$at], 'end' => $folded['to'][$end - 1]];
        }

        // A number, a document number or a date is the same data written another way: dashes of any length, slashes,
        // dots, brackets, no spaces, a country prefix
        if ($needle['key'] !== null) {
            $found = self::united([...$found, ...self::keyRuns($items, $needle)]);
        }

        return $found;
    }

    /**
     * The places where a text writes the datum's letters and digits with other joiners between them (or none), and
     * with or without a country prefix. Only the datum is cut, from its first to its last character: the numbers next to it
     * (a second phone, a postcode, a date) are other data and stay.
     *
     * @param  list<array{char: string, place: mixed}>  $items
     * @param  array{raw: string, folded: string, reduced: string, digits: ?string, key: ?string}  $needle
     * @return list<array{start: int, end: int}>
     */
    private static function keyRuns(array $items, array $needle): array
    {
        $places = [];
        $codes = [];
        $map = [];
        $lead = null;
        $plus = false;

        foreach ($items as $index => $item) {
            $char = $item['char'];
            $piece = self::keyPiece($char);

            // A number is only digits: a letter ends it, a word is never part of a phone
            if ($piece !== '' && ctype_digit((string) $needle['key']) && ! ctype_digit($piece)) {
                array_push($places, ...self::placesInRun($codes, $map, $lead, $plus, $needle));
                $codes = $map = [];
                $lead = null;
                $plus = false;

                continue;
            }

            if ($piece !== '') {
                foreach (preg_split('//u', $piece, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $code) {
                    $codes[] = $code;
                    $map[] = $index;
                }

                continue;
            }

            if (self::joins($char)) {
                // A plus or an opening bracket right before the digits belongs to the number
                if ($codes === [] && ($char === '+' || $char === '(')) {
                    $lead ??= $index;
                    $plus = $plus || $char === '+';
                } elseif ($codes === []) {
                    $lead = null;
                    $plus = false;
                }

                continue;
            }

            array_push($places, ...self::placesInRun($codes, $map, $lead, $plus, $needle));
            $codes = $map = [];
            $lead = null;
            $plus = false;
        }

        array_push($places, ...self::placesInRun($codes, $map, $lead, $plus, $needle));

        return $places;
    }

    /**
     * The places a text writes the datum's letters and digits as they are written in it, with its characters one by one.
     *
     * @param  array{raw: string, folded: string, reduced: string, digits: ?string, key: ?string}  $needle
     * @return list<array{start: int, end: int}>
     */
    private static function keyRunsIn(string $text, array $needle): array
    {
        if ($needle['key'] === null || ! mb_check_encoding($text, 'UTF-8')) {
            return [];
        }

        return self::keyRuns(array_map(static fn (array $char): array => ['char' => $char['char'], 'place' => null], self::characters($text, decode: false)), $needle);
    }

    /**
     * What a character adds to a run: its letters and digits, folded, or nothing.
     */
    private static function keyPiece(string $char): string
    {
        if (strlen($char) === 1) {
            return ctype_alnum($char) ? strtolower($char) : '';
        }

        $folded = mb_convert_case(class_exists(Normalizer::class) ? (Normalizer::normalize($char, Normalizer::FORM_D) ?: $char) : $char, MB_CASE_FOLD);

        return (string) preg_replace(self::KEPT, '', $folded);
    }

    /**
     * Whether a character may stand inside a number or an identifier: a space, an invisible one or one of the joiners.
     */
    private static function joins(string $char): bool
    {
        return in_array($char, self::JOINERS, true) || preg_match(self::SPACE, $char) === 1 || preg_match(self::INVISIBLE, $char) === 1;
    }

    /**
     * Where the datum is in one run of letters and digits.
     *
     * @param  list<string>  $codes  the run, one folded character at a time
     * @param  list<int>  $map  the item each of them comes from
     * @param  array{raw: string, folded: string, reduced: string, digits: ?string, key: ?string}  $needle
     * @return list<array{start: int, end: int}>
     */
    private static function placesInRun(array $codes, array $map, ?int $lead, bool $plus, array $needle): array
    {
        $key = (string) $needle['key'];

        if (count($codes) < self::MIN_DIGITS || $key === '') {
            return [];
        }

        $text = implode('', $codes);
        $found = [];

        foreach (self::candidates($needle) as ['text' => $candidate, 'whole' => $whole]) {
            $length = mb_strlen($candidate);
            $offset = 0;

            while (($at = mb_strpos($text, $candidate, $offset)) !== false) {
                $offset = $at + 1;
                $end = $at + $length - 1;

                // Another letter when it stops before a mark that goes with the letter before it
                if (preg_match('/^\p{M}/u', $codes[$end + 1] ?? '') === 1) {
                    continue;
                }

                // The part of a number without its country prefix only counts as a number apart, not glued to others
                if (! $whole && (($at > 0 && $map[$at - 1] === $map[$at] - 1) || (isset($map[$end + 1]) && $map[$end + 1] === $map[$end] + 1))) {
                    continue;
                }

                if (array_any($found, static fn (array $place): bool => $at <= $place['to'] && $end >= $place['from'])) {
                    continue;
                }

                $found[] = ['from' => $at, 'to' => $end];
            }
        }

        $places = [];

        foreach ($found as $place) {
            $start = $map[$place['from']];

            // The country prefix goes with the number: a plus or 00 and up to three digits before it. Digits stuck to it with no
            // plus are never taken for a prefix: they may be part of another number
            if ($needle['digits'] !== null && $place['from'] > 0) {
                $before = implode('', array_slice($codes, 0, $place['from']));

                if (($plus && preg_match('/^\d{1,3}$/', $before) === 1) || preg_match('/^00\d{1,3}$/', $before) === 1) {
                    $start = $plus && $lead !== null ? min($lead, $map[0]) : $map[0];
                }
            }

            $places[] = ['start' => $start, 'end' => $map[$place['to']]];
        }

        return $places;
    }

    /**
     * What is looked for in a run: the datum's letters and digits and, when it is a number typed with its country
     * prefix, the number without it. `whole` says whether it is the whole datum.
     *
     * @param  array{raw: string, folded: string, reduced: string, digits: ?string, key: ?string}  $needle
     * @return list<array{text: string, whole: bool}>
     */
    private static function candidates(array $needle): array
    {
        $key = (string) $needle['key'];
        $candidates = [['text' => $key, 'whole' => true]];

        if ($needle['digits'] === null) {
            return $candidates;
        }

        // `+34…` carries a code of one to three digits, `0034…` the same after the two zeros, and `34 600…` is told by
        // its first group: one to three digits followed by a number
        $strips = match (true) {
            preg_match('/^[\s(]*\+/', $needle['raw']) === 1 => [1, 2, 3],
            preg_match('/^[\s(]*00/', $needle['raw']) === 1 => [2, 3, 4, 5],
            preg_match('/^[\s(]*(\d{1,3})(?!\d)/', $needle['raw'], $first) === 1 => [strlen($first[1])],
            // Eleven digits or more typed all together (`34600000000`) carry a code of two or three
            preg_match('/^\s*\d{11,15}\s*$/', $needle['raw']) === 1 => [2, 3],
            default => [],
        };

        foreach ($strips as $strip) {
            if (strlen($key) - $strip >= self::NATIONAL_DIGITS) {
                $candidates[] = ['text' => substr($key, $strip), 'whole' => false];
            }
        }

        return $candidates;
    }

    /**
     * Places that touch each other are one place.
     *
     * @param  list<array{start: int, end: int}>  $places
     * @return list<array{start: int, end: int}>
     */
    private static function united(array $places): array
    {
        usort($places, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        $united = [];

        foreach ($places as $place) {
            $last = array_key_last($united);

            if ($last !== null && $place['start'] <= $united[$last]['end']) {
                $united[$last]['end'] = max($united[$last]['end'], $place['end']);

                continue;
            }

            $united[] = $place;
        }

        return $united;
    }

    /**
     * @param  list<array{char: string, place: mixed}>  $items
     * @param  array{start: int, end: int}  $match
     */
    private static function cutsAWord(array $items, array $match): bool
    {
        $first = $items[$match['start']]['char'];
        $last = $items[$match['end']]['char'];
        $before = $items[$match['start'] - 1]['char'] ?? '';
        $after = $items[$match['end'] + 1]['char'] ?? '';
        $inWord = static fn (string $char): bool => $char !== '' && preg_match('/^[\p{L}\p{N}\p{M}]$/u', $char) === 1;

        return ($inWord($first) && $inWord($before)) || ($inWord($last) && $inWord($after));
    }

    /**
     * @param  list<array{char: string, place: mixed}>  $items
     */
    private static function readable(array $items, int $from, int $to): string
    {
        $text = '';

        for ($at = $from; $at <= $to; $at++) {
            $char = $items[$at]['char'] ?? '';
            $text .= $char === "\u{0001}" ? ' ' : $char;
        }

        return (string) preg_replace('/\s+/u', ' ', $text);
    }

    /**
     * Whether the datum is anywhere in the text as it is written, in any case: literally, as entities or as a
     * percent-encoded address. It finds what the parts that read the text do not (a script, a tag name).
     *
     * @param  array{raw: string, folded: string, reduced: string, digits: ?string, key: ?string}  $needle
     */
    private static function residue(string $html, array $needle): bool
    {
        // As written, with its entities decoded and percent- or form-decoded (`%40`, `+`), in either order
        $variants = [
            $html,
            self::unescape($html),
            self::unescapeForm($html),
            self::entities($html),
            self::entities(self::unescape($html)),
            self::entities(self::unescapeForm($html)),
            self::unescape(self::entities($html)),
            self::unescapeForm(self::entities($html)),
        ];

        return array_any($variants, fn (string $variant): bool => self::saysFolded($variant, $needle, links: false) || self::keyRunsIn($variant, $needle) !== []);
    }

    /**
     * How many times a folded text has a folded datum, not counting where it stops before a mark that goes with the
     * letter before it (`i` in `í`, which is another letter).
     */
    private static function occurrences(string $haystack, string $needle): int
    {
        $count = 0;
        $length = mb_strlen($needle);
        $offset = 0;

        while (($at = mb_strpos($haystack, $needle, $offset)) !== false) {
            $offset = $at + $length;

            if (preg_match('/^\p{M}/u', mb_substr($haystack, $offset, 1)) !== 1) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Whether a text says the datum, folded. With `$links`, a number also counts when the text writes the same digits.
     *
     * @param  array{raw: string, folded: string, reduced: string, digits: ?string, key: ?string}  $needle
     */
    private static function saysFolded(string $text, array $needle, bool $links): bool
    {
        if (mb_check_encoding($text, 'UTF-8')) {
            if (self::occurrences(self::foldQuick($text), $needle['folded']) > 0) {
                return true;
            }
        } elseif (stripos($text, $needle['raw']) !== false) {
            return true;
        }

        return $links && self::sameNumber($text, $needle);
    }

    /**
     * Whether a text writes the phone as a whole number: its digits, or the number without the country prefix when it
     * was typed with one, with or without a country prefix written before (a plus, `00` or up to three digits). More
     * digits glued to it make another number, which is never the datum.
     *
     * @param  array{raw: string, folded: string, reduced: string, digits: ?string, key: ?string}  $needle
     */
    private static function sameNumber(string $text, array $needle): bool
    {
        if ($needle['digits'] === null || preg_match_all('/\+?\d[\d\s().\-]*/', $text, $groups) === 0) {
            return false;
        }

        $candidates = self::candidates($needle);

        foreach ($groups[0] as $group) {
            $number = (string) preg_replace('/\D+/', '', $group);

            // The address holds the national number of a datum typed with its prefix (`tel:600000000` for `+34 600 000 000`,
            // `tel:22123456` for `+47 22 12 34 56`): the whole number of the link, and what is left of the datum is a prefix
            if (strlen($number) >= self::MIN_DIGITS && strlen($number) < strlen($needle['digits']) && str_ends_with($needle['digits'], $number) && preg_match('/^(?:00)?\d{1,3}$/', substr($needle['digits'], 0, strlen($needle['digits']) - strlen($number))) === 1) {
                return true;
            }

            foreach ($candidates as ['text' => $candidate, 'whole' => $whole]) {
                if ($number === $candidate) {
                    return true;
                }

                $before = substr($number, 0, strlen($number) - strlen($candidate));

                if ($whole && strlen($number) > strlen($candidate) && str_ends_with($number, $candidate) && preg_match('/^(?:00)?\d{1,3}$/', $before) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<array{type: string, raw: string, chars: list<array{char: string, from: int, to: int}>, tag: string, raw_element: bool}>  $parsed
     * @param  array{raw: string, folded: string, reduced: string, digits: ?string, key: ?string}  $needle
     */
    private static function attributeHits(array $parsed, array $needle): int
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
     * @param  list<array{type: string, raw: string, chars: list<array{char: string, from: int, to: int}>, tag: string, raw_element: bool}>  $parsed
     * @param  array{raw: string, folded: string, reduced: string, digits: ?string, key: ?string}  $needle
     */
    private static function commentHits(array $parsed, array $needle): int
    {
        $hits = 0;

        foreach ($parsed as $segment) {
            if ($segment['type'] === 'comment') {
                $hits += self::saysFolded($segment['raw'], $needle, links: true) || self::saysFolded(self::unescape($segment['raw']), $needle, links: true) || self::saysFolded(self::unescapeForm($segment['raw']), $needle, links: true)
                    || array_any([$segment['raw'], self::unescape($segment['raw']), self::unescapeForm($segment['raw'])], static fn (string $variant): bool => self::keyRunsIn($variant, $needle) !== []) ? 1 : 0;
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
     * How many times an attribute value says it, folded, as written, percent-encoded or as a form encodes it (where
     * `+` is a space). A number also counts, in a link, when the value writes the same digits.
     *
     * @param  array{raw: string, folded: string, reduced: string, digits: ?string, key: ?string}  $needle
     */
    private static function occurrencesIn(string $value, array $needle): int
    {
        $decoded = self::entities($value);
        $count = 0;

        foreach ([$decoded, self::unescape($decoded), self::unescapeForm($decoded)] as $variant) {
            $count = max($count, mb_check_encoding($variant, 'UTF-8') ? self::occurrences(self::foldQuick($variant), $needle['folded']) : 0);
        }

        if ($count === 0 && $needle['key'] !== null) {
            foreach ([$decoded, self::unescape($decoded), self::unescapeForm($decoded)] as $variant) {
                $count = max($count, count(self::keyRunsIn($variant, $needle)));
            }
        }

        if ($count === 0 && (self::sameNumber($decoded, $needle) || self::sameNumber(self::unescape($decoded), $needle) || self::sameNumber(self::unescapeForm($decoded), $needle))) {
            return 1;
        }

        return $count;
    }

    /**
     * Refuses a datum that is a number, a document number or a date when a place has more digits (or letters, when the
     * datum has them) stuck to it with nothing between: it may be a part of a longer number (a bank account, a case
     * number) and covering it would take a piece out of data that is not the datum's. A neighbour after a space, a dash,
     * a dot, a tag or a line break is another number and stays.
     *
     * @param  list<array{char: string, place: mixed}>  $items
     * @param  list<array{start: int, end: int}>  $matches
     * @param  array{raw: string, folded: string, reduced: string, digits: ?string, key: ?string}  $needle
     */
    private static function assertNotGlued(array $items, array $matches, array $needle): void
    {
        if ($needle['key'] === null) {
            return;
        }

        $digitsOnly = ctype_digit($needle['key']);

        foreach ($matches as $match) {
            foreach ([$items[$match['start'] - 1] ?? null, $items[$match['end'] + 1] ?? null] as $neighbour) {
                $piece = $neighbour === null ? '' : self::keyPiece($neighbour['char']);

                if ($piece !== '' && (! $digitsOnly || ctype_digit($piece))) {
                    throw LegalRedactionRefusedException::because(LegalRedactionRefusal::AmbiguousNumber);
                }
            }
        }
    }

    /**
     * The same for an address: written as it is, percent-encoded or as a form encodes it.
     *
     * @param  array{raw: string, folded: string, reduced: string, digits: ?string, key: ?string}  $needle
     */
    private static function assertAddressNotGlued(string $value, array $needle): void
    {
        if ($needle['key'] === null) {
            return;
        }

        $decoded = self::entities($value);

        foreach ([$decoded, self::unescape($decoded), self::unescapeForm($decoded)] as $variant) {
            if (! mb_check_encoding($variant, 'UTF-8')) {
                continue;
            }

            $items = array_map(static fn (array $char): array => ['char' => $char['char'], 'place' => null], self::characters($variant, decode: false));
            self::assertNotGlued($items, self::matchesIn($items, $needle), $needle);
        }
    }

    /**
     * @param  list<array{char: string, place: mixed}>  $items
     * @param  list<array{start: int, end: int}>  $matches
     */
    private static function touchesALabel(array $items, array $matches): bool
    {
        if ($matches === []) {
            return false;
        }

        $text = implode('', array_column($items, 'char'));

        if (preg_match_all('/\{\{[^{}]*\}\}/u', $text, $labels, PREG_OFFSET_CAPTURE) === 0) {
            return false;
        }

        foreach ($labels[0] as [$label, $byte]) {
            $start = mb_strlen(substr($text, 0, (int) $byte));
            $end = $start + mb_strlen($label) - 1;

            foreach ($matches as $match) {
                if ($match['start'] <= $end && $match['end'] >= $start) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<array{type: string, raw: string, chars: list<array{char: string, from: int, to: int}>, tag: string, raw_element: bool}>  $parsed
     * @param  list<array{char: string, place: array{segment: int, from: int, to: int, whole: bool}|null}>  $items
     * @param  array{raw: string, folded: string, reduced: string, digits: ?string, key: ?string}  $needle
     * @param  list<array{start: int, end: int}>  $matches
     */
    private static function rebuild(array $parsed, array $items, array $needle, array $matches): string
    {
        // What to cut from each text, in bytes, and where the mark goes (the first piece of each match)
        $cuts = [];
        $removed = [];

        foreach ($matches as $match) {
            $markPlaced = false;

            for ($at = $match['start']; $at <= $match['end']; $at++) {
                $place = $items[$at]['place'] ?? null;

                if ($place === null) {
                    throw LegalRedactionRefusedException::because(LegalRedactionRefusal::UnsafePlace);
                }

                if ($place['whole']) {
                    $removed[$place['segment']] = true;

                    continue;
                }

                $cuts[$place['segment']][] = ['from' => $place['from'], 'to' => $place['to'], 'mark' => ! $markPlaced];
                $markPlaced = true;
            }
        }

        $result = '';

        foreach ($parsed as $index => $segment) {
            if (isset($removed[$index])) {
                continue;
            }

            if ($segment['type'] === 'text') {
                $result .= self::cut($segment['raw'], $cuts[$index] ?? []);

                continue;
            }

            $result .= match (true) {
                $segment['type'] === 'comment' => self::coverComment($segment['raw'], $needle),
                $segment['type'] === 'tag' && ! str_starts_with($segment['raw'], '</') => self::cleanTag($segment['raw'], $needle),
                default => $segment['raw'],
            };
        }

        return $result;
    }

    /**
     * A comment with the datum replaced by the mark, wherever it is, written the way it is read.
     *
     * @param  array{raw: string, folded: string, reduced: string, digits: ?string, key: ?string}  $needle
     */
    private static function coverComment(string $comment, array $needle): string
    {
        $items = array_map(static fn (array $char): array => ['char' => $char['char'], 'place' => ['segment' => 0, 'from' => $char['from'], 'to' => $char['to'], 'whole' => false]], self::characters($comment, decode: false));
        $cuts = [];
        $matches = self::matchesIn($items, $needle);
        self::assertNotGlued($items, $matches, $needle);

        foreach ($matches as $match) {
            for ($at = $match['start']; $at <= $match['end']; $at++) {
                $cuts[] = ['from' => $items[$at]['place']['from'], 'to' => $items[$at]['place']['to'], 'mark' => $at === $match['start']];
            }
        }

        return self::cut($comment, $cuts);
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

    /**
     * @param  array{raw: string, folded: string, reduced: string, digits: ?string, key: ?string}  $needle
     */
    private static function cleanTag(string $tag, array $needle): string
    {
        foreach (self::attributes($tag) as $attribute) {
            if (self::occurrencesIn($attribute['value'], $needle) === 0) {
                continue;
            }

            if (in_array($attribute['name'], self::LINK_ATTRIBUTES, true)) {
                // An address that holds the datum as a whole number loses it. One that holds it inside a longer number is not
                // the datum's: nothing is changed and the person is told
                $decoded = self::entities($attribute['value']);

                if (! (self::sameNumber($decoded, $needle) || self::sameNumber(self::unescape($decoded), $needle) || self::sameNumber(self::unescapeForm($decoded), $needle))) {
                    self::assertAddressNotGlued($attribute['value'], $needle);
                }

                $tag = str_replace($attribute['raw'], '', $tag);
            } elseif (in_array($attribute['name'], self::TEXT_ATTRIBUTES, true)) {
                $tag = str_replace($attribute['raw'], ' '.$attribute['name'].'="'.htmlspecialchars(self::coverText(self::entities($attribute['value']), $needle), ENT_QUOTES | ENT_HTML5, 'UTF-8').'"', $tag);
            } else {
                throw LegalRedactionRefusedException::because(LegalRedactionRefusal::UnsafePlace);
            }
        }

        return $tag;
    }

    /**
     * A text people read with the datum replaced by the mark; when it says it in a way that cannot be cut out (the same
     * digits written another way), all of it goes.
     *
     * @param  array{raw: string, folded: string, reduced: string, digits: ?string, key: ?string}  $needle
     */
    private static function coverText(string $text, array $needle): string
    {
        $items = array_map(static fn (array $char): array => ['char' => $char['char'], 'place' => ['segment' => 0, 'from' => $char['from'], 'to' => $char['to'], 'whole' => false]], self::characters($text, decode: false));
        $matches = self::matchesIn($items, $needle);

        if ($matches === []) {
            return self::MARK;
        }

        self::assertNotGlued($items, $matches, $needle);

        $cuts = [];

        foreach ($matches as $match) {
            for ($at = $match['start']; $at <= $match['end']; $at++) {
                $cuts[] = ['from' => $items[$at]['place']['from'], 'to' => $items[$at]['place']['to'], 'mark' => $at === $match['start']];
            }
        }

        return self::cut($text, $cuts);
    }
}
