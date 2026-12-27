<?php

declare(strict_types=1);

namespace App\Domain\Legal\Text;

use App\Domain\Legal\Enums\LegalDatumPlaceKind;
use App\Domain\Legal\Enums\LegalRedactionRefusal;
use App\Domain\Legal\Exceptions\LegalRedactionRefusedException;

/**
 * Finds a datum (an address, an email, a name, a number) in the HTML of a legal text and covers the places a person
 * chose (core#1286).
 *
 * The search is generous and decides nothing: whatever looks like the datum is a place, and the person says which ones
 * are. The same pattern looks in what is read, in the attributes and in the comments, so what is found in one is found in
 * the others. Capitals, accents, entities, kinds of space, invisible characters, tags in the middle and, next to a digit,
 * the separators do not matter.
 *
 * Covering changes the bytes of the chosen places and not one more: what is shown as the match is what goes.
 */
final class LegalDatumRedaction
{
    public const string MARK = '[dato retirado]';

    public const int MIN_LENGTH = 3;

    public const int MAX_LENGTH = 200;

    /** How much of a long paragraph is kept on each side of a place */
    public const int CONTEXT = 1000;

    /** How much of an address is shown whole */
    private const int ADDRESS = 500;

    private const string TAG = '#<!--.*?-->|<!\[CDATA\[.*?\]\]>|<![^>]*+>|</?[A-Za-z][^\s/>]*+(?:\s++[^\s=/>]++(?:\s*+=\s*+(?:"[^"]*+"|\'[^\']*+\'|[^\s"\'>]++))?+)*+\s*+/?+>#s';

    private const string ATTRIBUTE = '/\s++[^\s=\/>]++(?:\s*+=\s*+(?:"[^"]*+"|\'[^\']*+\'|[^\s"\'>]++))?+/';

    /** Tags that begin or end something read apart. A datum may run through any other */
    private const array BLOCKS = ['p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'table', 'caption', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'blockquote', 'pre', 'hr', 'figure', 'figcaption', 'section', 'article', 'header', 'footer', 'aside', 'nav', 'main', 'address', 'details', 'summary'];

    /** Attributes with an address people follow: the address goes, the text stays */
    private const array LINKS = ['href', 'xlink:href', 'cite'];

    /** Attributes with a text people read */
    private const array HINTS = ['title', 'alt', 'aria-label'];

    /** What may stand between two characters of a datum when one of them is a digit */
    private const string SEPARATORS = '(?: *+[.,_()\/+\-\x{00B7}\x{2022}\x{2044}]){0,3} *+';

    /**
     * Every place of the text that says the datum, in order.
     *
     * @return list<LegalDatumPlace>
     *
     * @throws LegalRedactionRefusedException when the datum is too short or too long
     */
    public static function find(string $html, string $datum): array
    {
        $pattern = self::pattern($datum);
        $read = new LegalReadableText;
        $places = [];
        $at = 0;
        $raw = null;

        foreach ([...LegalReadableText::matchAll(self::TAG, $html), ['', strlen($html)]] as [$tag, $start]) {
            if ($start > $at) {
                $text = substr($html, $at, $start - $at);

                if ($raw === null) {
                    $read->add($text, $at);
                } else {
                    // Inside a script or a style: not read by anybody, and cutting it would break it
                    array_push($places, ...self::placesIn($text, $at, $pattern, LegalDatumPlaceKind::Unsafe));
                }
            }

            $at = $start + strlen($tag);
            $name = preg_match('#^</?([A-Za-z][^\s/>]*)#', $tag, $named) === 1 ? strtolower($named[1]) : '';

            if ($raw !== null) {
                $raw = $tag === "</{$raw}>" || ($name === $raw && str_starts_with($tag, '</')) ? null : $raw;
            } elseif (str_starts_with($tag, '<!')) {
                // A comment, a declaration or anything else a browser does not show. What opens and closes it is never touched
                [$opens, $closes] = match (true) {
                    str_starts_with($tag, '<!--') => [4, strlen($tag) > 6 && str_ends_with($tag, '-->') ? 3 : 1],
                    str_starts_with($tag, '<![CDATA[') => [9, str_ends_with($tag, ']]>') ? 3 : 1],
                    default => [2, 1],
                };
                array_push($places, ...self::placesIn(substr($tag, $opens, max(0, strlen($tag) - $opens - $closes)), $start + $opens, $pattern, LegalDatumPlaceKind::Comment));
            } elseif ($name !== '') {
                if ($name === 'br') {
                    $read->space($start, strlen($tag));
                } elseif (in_array($name, self::BLOCKS, true)) {
                    $read->separate($start, strlen($tag));
                } elseif (in_array($name, ['script', 'style'], true) && ! str_starts_with($tag, '</')) {
                    $read->separate($start, strlen($tag));
                    $raw = $name;
                }

                array_push($places, ...self::placesInTag($html, $name, $tag, $start, $pattern));
            }
        }

        foreach ($read->find($pattern) as $found) {
            $places[] = self::place($html, 0, $found, $found['label'] ? LegalDatumPlaceKind::Unsafe : LegalDatumPlaceKind::Text);
        }

        usort($places, static fn (LegalDatumPlace $a, LegalDatumPlace $b): int => $a->from <=> $b->from);

        return $places;
    }

    /**
     * The text with those places covered, which `find()` gave for this very text. Nothing else changes.
     *
     * @param  list<LegalDatumPlace>  $places
     */
    public static function cover(string $html, array $places): string
    {
        $edits = [];

        foreach ($places as $place) {
            array_push($edits, ...self::editsOf($html, $place));
        }

        usort($edits, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $result = '';
        $at = 0;

        foreach ($edits as [$from, $to, $instead]) {
            if ($from < $at) {
                throw LegalRedactionRefusedException::because(LegalRedactionRefusal::Changed);
            }

            $result .= substr($html, $at, $from - $at).$instead;
            $at = $to;
        }

        return $result.substr($html, $at);
    }

    /**
     * What covering a place changes: from a byte to another, and what goes there.
     *
     * @return list<array{0: int, 1: int, 2: string}>
     */
    private static function editsOf(string $html, LegalDatumPlace $place): array
    {
        if ($place->kind !== LegalDatumPlaceKind::Text) {
            return match ($place->kind) {
                LegalDatumPlaceKind::Unsafe => throw LegalRedactionRefusedException::because(LegalRedactionRefusal::Changed),
                LegalDatumPlaceKind::Link => [[$place->from, $place->to, '']],
                default => [[$place->from, $place->to, self::MARK]],
            };
        }

        // The tags in the middle stay, so what they open or close is not left halfway. A line break goes with the datum
        $edits = [[$place->from, $place->from, self::MARK]];
        $at = $place->from;

        foreach ([...LegalReadableText::matchAll(self::TAG, substr($html, $place->from, $place->to - $place->from)), ['', $place->to - $place->from]] as [$tag, $offset]) {
            $start = $place->from + $offset;
            $end = $start + strlen($tag);
            $edits[] = [$at, $start, ''];

            if (preg_match('#^<br\b#i', $tag) === 1) {
                $edits[] = [$start, $end, ''];
            }

            $at = $end;
        }

        return $edits;
    }

    /**
     * What is asked for, trimmed: a text of a sensible length with something to look for.
     *
     * @throws LegalRedactionRefusedException
     */
    public static function validated(#[\SensitiveParameter] string $datum): string
    {
        $datum = mb_check_encoding($datum, 'UTF-8') ? trim((string) preg_replace('/[\s\p{Z}\p{Cc}]+/u', ' ', $datum)) : '';

        if (mb_strlen($datum) < self::MIN_LENGTH || preg_match('/[\p{L}\p{N}]/u', LegalReadableText::fold($datum)) !== 1) {
            throw LegalRedactionRefusedException::because(LegalRedactionRefusal::TooShort);
        }

        if (mb_strlen($datum) > self::MAX_LENGTH) {
            throw LegalRedactionRefusedException::because(LegalRedactionRefusal::TooLong);
        }

        return $datum;
    }

    /**
     * The one pattern for every place. Between two characters, when one is a digit, any usual separator or none will do
     * (`600 000 000`, `600-000.000`, `12345678Z`). Between letters it is what was typed.
     */
    private static function pattern(#[\SensitiveParameter] string $datum): string
    {
        $pattern = '';
        $between = '';
        $last = null;

        foreach (mb_str_split(LegalReadableText::fold(self::validated($datum))) as $char) {
            if (preg_match('/^[\p{L}\p{N}]$/u', $char) !== 1) {
                $between .= $char;

                continue;
            }

            $pattern .= match (true) {
                $last !== null && (ctype_digit($last) || ctype_digit($char)) => self::SEPARATORS,
                // Before a number, a plus or a bracket that may not be there
                $last === null => self::edge($between, optional: ctype_digit($char)),
                default => self::literal($between),
            }.preg_quote($char, '/');
            $between = '';
            $last = $char;
        }

        $pattern .= self::edge($between, optional: ctype_digit((string) $last));

        // The mark of something covered before is never the datum
        return '/'.preg_quote(LegalReadableText::fold(self::MARK), '/').'(*SKIP)(*F)|'.$pattern.'/u';
    }

    /**
     * What was typed. A space or a dash is any number of spaces, or what may be written instead (`García-López`, `García
     * López`, `ana.perez@`, `/ana-perez`).
     */
    private static function literal(string $text): string
    {
        return (string) preg_replace('/(?: |\\\\-)+/', '(?: *+[._+\-] *+| ++)', preg_quote($text, '/'));
    }

    /**
     * What was typed before the first letter or digit, or after the last: nothing there stands for a space, which would go
     * with the datum.
     */
    private static function edge(string $text, bool $optional): string
    {
        $edge = (string) preg_replace('/\\\\-/', '[._+\-]', preg_quote($text, '/'));

        return $optional && $edge !== '' ? '(?:'.$edge.')?' : $edge;
    }

    /**
     * @return list<LegalDatumPlace>
     */
    private static function placesInTag(string $html, string $element, string $tag, int $at, string $pattern): array
    {
        $places = [];

        foreach (LegalReadableText::matchAll(self::ATTRIBUTE, $tag) as [$attribute, $offset]) {
            $parts = explode('=', $attribute, 2);

            if (! isset($parts[1])) {
                continue;
            }

            $name = strtolower(trim($parts[0]));
            $value = trim($parts[1]);
            $quoted = in_array($value[0] ?? '', ['"', "'"], true);
            $inside = $quoted ? substr($value, 1, -1) : $value;

            if ($quoted && in_array($name, self::HINTS, true)) {
                array_push($places, ...self::placesIn($inside, $at + $offset + strlen($attribute) - strlen($inside) - 1, $pattern, LegalDatumPlaceKind::Hint));

                continue;
            }

            // An address may write it percent-encoded, or as a form does
            $address = LegalReadableText::decode($inside);
            $says = array_values(array_filter(array_map(
                static fn (string $written): ?LegalDatumPlace => self::firstIn(mb_scrub($written, 'UTF-8'), $pattern),
                array_values(array_unique([$inside, rawurldecode($address), urldecode($address)])),
            )));

            if ($says === []) {
                continue;
            }

            $link = in_array($name, self::LINKS, true) && ! array_any($says, static fn (LegalDatumPlace $place): bool => $place->kind === LegalDatumPlaceKind::Unsafe);
            $linkText = $link && $element === 'a' ? self::linkText($html, $at + strlen($tag)) : null;

            $places[] = new LegalDatumPlace(
                $link ? LegalDatumPlaceKind::Link : LegalDatumPlaceKind::Unsafe,
                $at + $offset,
                $at + $offset + strlen($attribute),
                // A link shows its address, which is what goes. Where nothing goes, only the datum and what is around it
                $link ? '' : $says[0]->before,
                $link ? self::shortened($address, $says[0]) : $says[0]->match,
                $link ? '' : $says[0]->after,
                sha1($name."\0".$address."\0".$linkText),
                $linkText,
            );
        }

        return $places;
    }

    /**
     * What a link that opens there says, up to where it closes.
     */
    private static function linkText(string $html, int $at): ?string
    {
        $closes = preg_match('#</a[\s>]#i', $html, $match, PREG_OFFSET_CAPTURE, $at) === 1 ? $match[0][1] : null;
        $text = $closes === null ? '' : trim(self::readable(substr($html, $at, $closes - $at), true));

        return $text === '' ? null : mb_substr($text, 0, self::CONTEXT);
    }

    /**
     * An address as it is, or the part that says the datum when it is too long to be read.
     */
    private static function shortened(string $address, LegalDatumPlace $says): string
    {
        return mb_strlen($address) <= self::ADDRESS ? $address : '…'.mb_substr($says->before, -intdiv(self::ADDRESS, 2)).$says->match.mb_substr($says->after, 0, intdiv(self::ADDRESS, 2)).'…';
    }

    /**
     * The places of a text that is read on its own (a title, a comment, a script).
     *
     * @return list<LegalDatumPlace>
     */
    private static function placesIn(string $text, int $at, string $pattern, LegalDatumPlaceKind $kind): array
    {
        $read = new LegalReadableText;
        $read->add($text, 0);

        return array_map(static fn (array $found): LegalDatumPlace => self::place($text, $at, $found, $found['label'] ? LegalDatumPlaceKind::Unsafe : $kind), $read->find($pattern));
    }

    /**
     * The first place of an address, with what is around it. Only that one is shown, and the address goes or stays whole.
     */
    private static function firstIn(string $address, string $pattern): ?LegalDatumPlace
    {
        $read = new LegalReadableText;
        $read->add($address, 0);
        $found = $read->first($pattern);

        return $found === null ? null : self::place($address, 0, $found, $found['label'] ? LegalDatumPlaceKind::Unsafe : LegalDatumPlaceKind::Link);
    }

    /**
     * @param  array{from: int, to: int, block_from: ?int, block_to: ?int, label: bool}  $found
     */
    private static function place(string $html, int $at, array $found, LegalDatumPlaceKind $kind): LegalDatumPlace
    {
        $plain = $kind === LegalDatumPlaceKind::Text || $kind === LegalDatumPlaceKind::Unsafe;
        $start = $found['block_from'] ?? 0;
        $before = self::readable(substr($html, $start, $found['from'] - $start), $plain);
        $match = self::readable(substr($html, $found['from'], $found['to'] - $found['from']), $plain);
        $after = self::readable(substr($html, $found['to'], ($found['block_to'] ?? strlen($html)) - $found['to']), $plain);

        return new LegalDatumPlace(
            $kind,
            $at + $found['from'],
            $at + $found['to'],
            mb_substr(ltrim($before), -self::CONTEXT),
            $match,
            mb_substr(rtrim($after), 0, self::CONTEXT),
            sha1(ltrim($before)."\0".$match."\0".rtrim($after)),
        );
    }

    private static function readable(string $html, bool $tags): string
    {
        if ($tags) {
            $html = (string) preg_replace_callback(self::TAG, static fn (array $tag): string => preg_match('#^<br\b#i', $tag[0]) === 1 ? ' ' : '', $html);
        }

        return (string) preg_replace('/[\s\p{Z}]+/u', ' ', LegalReadableText::decode($html));
    }
}
