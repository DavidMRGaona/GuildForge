<?php

declare(strict_types=1);

namespace App\Domain\Legal\Text;

use App\Domain\Legal\Enums\LegalDiffKind;

/**
 * Compares two legal texts as people read them (core#1286): by paragraph first, then by word inside the paragraphs
 * that changed. It reads the text, not the HTML, so the way the editor writes it never shows as a change.
 */
final class LegalTextDiff
{
    /** Paragraphs of both texts multiplied: past it, the comparison would take too long and too much memory */
    private const int MAX_BLOCK_PRODUCT = 1_000_000;

    private const int MAX_WORD_PRODUCT = 250_000;

    /** Share of the words two paragraphs have in common to be told as one that changed */
    private const float SIMILARITY = 0.4;

    /**
     * @return list<LegalDiffBlock>|null null when the texts are too long to compare
     */
    public static function compare(string $before, string $after): ?array
    {
        $old = self::blocks($before);
        $new = self::blocks($after);

        if (count($old) * count($new) > self::MAX_BLOCK_PRODUCT) {
            return null;
        }

        $operations = self::align($old, $new);
        $blocks = [];
        $removed = [];
        $added = [];

        foreach ($operations as [$kind, $text]) {
            if ($kind === LegalDiffKind::Same) {
                array_push($blocks, ...self::pair($removed, $added));
                $removed = [];
                $added = [];
                $blocks[] = new LegalDiffBlock([new LegalDiffSegment(LegalDiffKind::Same, $text)]);
            } elseif ($kind === LegalDiffKind::Removed) {
                $removed[] = $text;
            } else {
                $added[] = $text;
            }
        }

        array_push($blocks, ...self::pair($removed, $added));

        return $blocks;
    }

    /**
     * What left and what came in between two paragraphs that stayed. A paragraph that left and one that came in are
     * one paragraph that changed only when they share enough words (their words tell what changed): otherwise one is
     * removed whole and the other added whole.
     *
     * @param  list<string>  $removed
     * @param  list<string>  $added
     * @return list<LegalDiffBlock>
     */
    private static function pair(array $removed, array $added): array
    {
        $blocks = [];
        $next = 0;

        foreach ($removed as $text) {
            $match = null;

            for ($candidate = $next; $candidate < count($added); $candidate++) {
                if (self::similar($text, $added[$candidate])) {
                    $match = $candidate;

                    break;
                }
            }

            if ($match === null) {
                $blocks[] = new LegalDiffBlock([new LegalDiffSegment(LegalDiffKind::Removed, $text)]);

                continue;
            }

            for (; $next < $match; $next++) {
                $blocks[] = new LegalDiffBlock([new LegalDiffSegment(LegalDiffKind::Added, $added[$next])]);
            }

            $blocks[] = new LegalDiffBlock(self::words($text, $added[$match]));
            $next = $match + 1;
        }

        for (; $next < count($added); $next++) {
            $blocks[] = new LegalDiffBlock([new LegalDiffSegment(LegalDiffKind::Added, $added[$next])]);
        }

        return $blocks;
    }

    /**
     * Whether the two texts read the same.
     */
    public static function same(string $before, string $after): bool
    {
        return self::blocks($before) === self::blocks($after);
    }

    /**
     * The paragraphs of a text as people read them.
     *
     * @return list<string>
     */
    public static function blocks(string $html): array
    {
        $text = (string) preg_replace('#</(?:p|li|h[1-6]|div|tr|td|th|blockquote|ul|ol|table)\s*>|<br\s*/?>#i', "\n", $html);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $blocks = [];

        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $text)) as $line) {
            $line = trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $line));

            if ($line !== '') {
                $blocks[] = $line;
            }
        }

        return $blocks;
    }

    private static function similar(string $before, string $after): bool
    {
        $old = array_unique(preg_split('/\s+/u', mb_strtolower($before), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $new = array_unique(preg_split('/\s+/u', mb_strtolower($after), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $union = count(array_unique([...$old, ...$new]));

        return $union > 0 && count(array_intersect($old, $new)) / $union >= self::SIMILARITY;
    }

    /**
     * @param  list<string>  $old
     * @param  list<string>  $new
     * @return list<array{0: LegalDiffKind, 1: string}>
     */
    private static function align(array $old, array $new): array
    {
        $n = count($old);
        $m = count($new);
        $table = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));

        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $table[$i][$j] = $old[$i] === $new[$j] ? $table[$i + 1][$j + 1] + 1 : max($table[$i + 1][$j], $table[$i][$j + 1]);
            }
        }

        $operations = [];
        $i = 0;
        $j = 0;

        while ($i < $n && $j < $m) {
            if ($old[$i] === $new[$j]) {
                $operations[] = [LegalDiffKind::Same, $old[$i]];
                $i++;
                $j++;
            } elseif ($table[$i + 1][$j] >= $table[$i][$j + 1]) {
                $operations[] = [LegalDiffKind::Removed, $old[$i++]];
            } else {
                $operations[] = [LegalDiffKind::Added, $new[$j++]];
            }
        }

        while ($i < $n) {
            $operations[] = [LegalDiffKind::Removed, $old[$i++]];
        }

        while ($j < $m) {
            $operations[] = [LegalDiffKind::Added, $new[$j++]];
        }

        return $operations;
    }

    /**
     * The words of a paragraph that changed.
     *
     * @return list<LegalDiffSegment>
     */
    private static function words(string $before, string $after): array
    {
        $old = preg_split('/(?<=\s)(?=\S)|(?<=\S)(?=\s)/u', $before) ?: [$before];
        $new = preg_split('/(?<=\s)(?=\S)|(?<=\S)(?=\s)/u', $after) ?: [$after];

        if (count($old) * count($new) > self::MAX_WORD_PRODUCT) {
            return [new LegalDiffSegment(LegalDiffKind::Removed, $before), new LegalDiffSegment(LegalDiffKind::Added, $after)];
        }

        $segments = [];

        foreach (self::align($old, $new) as [$kind, $text]) {
            $last = count($segments) - 1;

            if ($last >= 0 && $segments[$last]->kind === $kind) {
                $segments[$last] = new LegalDiffSegment($kind, $segments[$last]->text.$text);
            } else {
                $segments[] = new LegalDiffSegment($kind, $text);
            }
        }

        return array_values($segments);
    }
}
