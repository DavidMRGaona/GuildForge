<?php

declare(strict_types=1);

namespace App\Domain\Legal\Text;

use Normalizer;
use RuntimeException;

/**
 * What a piece of HTML says, folded to look for something in it (core#1286), and which bytes of the HTML each part of it
 * comes from.
 *
 * Folded means: entities decoded, no case, no accents, compatibility forms as ordinary ones (full-width digits,
 * ligatures), every kind of space, dash, apostrophe and quotes as the plain one and nothing invisible. The position of each byte is kept in runs, not one by one,
 * so a long text takes a few times its own size and no more.
 */
final class LegalReadableText
{
    /** Marks that are typed one way and printed another, as the plain ones: apostrophes, quotes and dashes */
    private const array PLAIN_MARKS = [
        "\u{2018}" => "'", "\u{2019}" => "'", "\u{201A}" => "'", "\u{201B}" => "'", "\u{02B9}" => "'", "\u{02BC}" => "'", "\u{2032}" => "'", "\u{00B4}" => "'", "\u{2039}" => "'", "\u{203A}" => "'", '`' => "'",
        "\u{201C}" => '"', "\u{201D}" => '"', "\u{201E}" => '"', "\u{201F}" => '"', "\u{2033}" => '"', "\u{00AB}" => '"', "\u{00BB}" => '"',
        "\u{2212}" => '-', "\u{2043}" => '-',
    ];

    /** Stands where a paragraph, a cell or anything else that is read apart begins or ends */
    private const string BREAK = "\x01";

    private string $text = '';

    /** @var list<int> where each run starts in the folded text */
    private array $starts = [];

    /** @var list<int> where it comes from in the HTML */
    private array $sources = [];

    /** @var list<int> how many bytes of the HTML it takes, or 0 when each folded byte is one byte there */
    private array $lengths = [];

    /** @var array<int, int> accents written apart after a letter: the folded length then, and the byte where they end */
    private array $accents = [];

    private static ?string $token = null;

    /**
     * Adds a text written in the HTML from that byte on.
     */
    public function add(string $written, int $at): void
    {
        foreach (self::matchAll($this->token(), $written) as [$token, $offset]) {
            $byte = $token[0];

            if ($byte < "\x80" && ($byte !== '&' || $token === '&')) {
                $this->run(strtolower(strtr($token, "\t\n\r\f\v`", "     '")), $at + $offset, 0);

                continue;
            }

            $folded = self::fold($byte === '&' ? self::decode($token) : $token);
            $end = $at + $offset + strlen($token);

            if ($folded !== '') {
                $this->run($folded, $at + $offset, strlen($token));
            } elseif (preg_match('/^\p{M}/u', $byte === '&' ? self::decode($token) : $token) === 1) {
                $this->accents[strlen($this->text)] = $end;
            }
        }
    }

    /**
     * A line break: read as a space.
     */
    public function space(int $at, int $length): void
    {
        $this->run(' ', $at, $length);
    }

    /**
     * What comes after is read apart from what came before.
     */
    public function separate(int $at, int $length): void
    {
        $this->run(self::BREAK, $at, $length);
    }

    /**
     * Where a pattern is, in bytes of the HTML, with the bounds of the paragraph it is in (null where the text starts or
     * ends) and whether it touches a label `{{like_this}}`.
     *
     * @return list<array{from: int, to: int, block_from: ?int, block_to: ?int, label: bool}>
     */
    public function find(string $pattern): array
    {
        $matches = self::matchAll($pattern, $this->text);
        $labels = $matches === [] ? [] : self::matchAll('/\{\{[^{}]*\}\}/', $this->text);

        return array_map(fn (array $match): array => $this->located($match[0], $match[1], $labels), $matches);
    }

    /**
     * @param  list<array{0: string, 1: int}>  $labels
     * @return array{from: int, to: int, block_from: ?int, block_to: ?int, label: bool}
     */
    private function located(string $match, int $start, array $labels): array
    {
        $end = $start + strlen($match);
        $opens = $start === 0 ? false : strrpos($this->text, self::BREAK, $start - strlen($this->text) - 1);
        $closes = strpos($this->text, self::BREAK, $end);

        return [
            'from' => $this->sourceStart($start),
            'to' => max($this->sourceEnd($end - 1), $this->accents[$end] ?? 0),
            'block_from' => $opens === false ? null : $this->sourceEnd($opens),
            'block_to' => $closes === false ? null : $this->sourceStart($closes),
            'label' => array_any($labels, static fn (array $label): bool => $start < $label[1] + strlen($label[0]) && $end > $label[1]),
        ];
    }

    /**
     * The same for the first match alone, whatever the number of them: a whole image may be written in an address. The
     * label is told of any of them.
     *
     * @return array{from: int, to: int, block_from: ?int, block_to: ?int, label: bool}|null
     */
    public function first(string $pattern): ?array
    {
        if (str_contains($this->text, '{{')) {
            $found = $this->find($pattern);

            return $found === [] ? null : ['label' => array_any($found, static fn (array $match): bool => $match['label'])] + $found[0];
        }

        $matched = preg_match($pattern, $this->text, $match, PREG_OFFSET_CAPTURE);

        if ($matched === false) {
            throw new RuntimeException('A legal text could not be read: '.preg_last_error_msg().'.');
        }

        return $matched === 0 ? null : $this->located($match[0][0], $match[0][1], []);
    }

    /**
     * A text folded the same way, with no positions: for what is looked for.
     */
    public static function fold(string $text): string
    {
        $text = strtr($text, self::PLAIN_MARKS);

        // Again after the case, which may write an accent apart. It answers false when it cannot, and "0" is not a failure
        foreach ([MB_CASE_FOLD, null] as $case) {
            $apart = Normalizer::normalize($text, Normalizer::FORM_KD);
            $text = is_string($apart) ? $apart : $text;
            $text = $case === null ? $text : mb_convert_case($text, $case);
        }

        $text = (string) preg_replace('/[\p{M}\p{Cf}\x{115F}\x{1160}\x{3164}\x{FFA0}]+/u', '', $text);

        return (string) preg_replace(['/[\s\p{Z}]/u', '/\p{Pd}/u'], [' ', '-'], $text);
    }

    /**
     * The entities of a text decoded as a browser does: the numeric ones and the oldest names also without the final semicolon.
     */
    public static function decode(string $text): string
    {
        if (! str_contains($text, '&')) {
            return $text;
        }

        $text = (string) preg_replace('/&(#\d{1,7}+|#[xX][0-9A-Fa-f]{1,6}+|(?:'.self::oldNames().'))(?![A-Za-z0-9]*;)/', '&$1;', $text);

        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Every match of a pattern with its byte. A pattern that cannot run must never read as "it is not there".
     *
     * @return list<array{0: string, 1: int}>
     */
    public static function matchAll(string $pattern, string $text): array
    {
        if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE) === false) {
            throw new RuntimeException('A legal text could not be read: '.preg_last_error_msg().'.');
        }

        return $matches[0];
    }

    private function run(string $folded, int $source, int $length): void
    {
        $this->starts[] = strlen($this->text);
        $this->sources[] = $source;
        $this->lengths[] = $length;
        $this->text .= $folded;
    }

    private function sourceStart(int $at): int
    {
        $run = $this->runOf($at);

        return $this->sources[$run] + ($this->lengths[$run] === 0 ? $at - $this->starts[$run] : 0);
    }

    private function sourceEnd(int $at): int
    {
        $run = $this->runOf($at);

        return $this->sources[$run] + ($this->lengths[$run] === 0 ? $at - $this->starts[$run] + 1 : $this->lengths[$run]);
    }

    private function runOf(int $at): int
    {
        $low = 0;
        $high = count($this->starts) - 1;

        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);

            if ($this->starts[$middle] <= $at) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        return $low;
    }

    /**
     * Plain characters together, or one entity, or one character of any other kind.
     */
    private function token(): string
    {
        return self::$token ??= '/[\x00-\x25\x27-\x7F]+|&(?:#\d{1,7};?|#[xX][0-9A-Fa-f]{1,6};?|[A-Za-z][A-Za-z0-9]{1,31};|(?:'.self::oldNames().'))|./us';
    }

    /**
     * The names browsers read without a semicolon (`&iacute`): those of the first 256 characters and the basic four.
     */
    private static function oldNames(): string
    {
        static $names = null;

        if ($names === null) {
            $table = array_filter(get_html_translation_table(HTML_ENTITIES, ENT_COMPAT | ENT_HTML401, 'UTF-8'), static fn (string $char): bool => mb_ord($char, 'UTF-8') < 256, ARRAY_FILTER_USE_KEY);
            $names = implode('|', array_map(static fn (string $entity): string => trim($entity, '&;'), $table));
        }

        return $names;
    }
}
