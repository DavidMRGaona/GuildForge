<?php

declare(strict_types=1);

namespace App\Domain\Legal\Text;

/**
 * One place of a version that says a datum, in the two texts the version keeps (core#1286): as written and as the page
 * showed it. Covering it covers both. Where only one of them says it, or it cannot be told that both are the same place,
 * each is a site apart.
 */
final readonly class LegalDatumSite
{
    private function __construct(
        /** In the text as written, with its labels */
        public ?LegalDatumPlace $written,
        /** In the page as it was shown */
        public ?LegalDatumPlace $shown,
    ) {}

    /**
     * @return list<self> in the order they are read
     */
    public static function of(string $written, string $shown, #[\SensitiveParameter] string $datum): array
    {
        $inWritten = LegalDatumRedaction::find($written, $datum);
        $inShown = LegalDatumRedaction::find($shown, $datum);
        $waiting = [];
        $pairs = [];

        foreach ($inShown as $s => $place) {
            $waiting[$place->kind->value.$place->context][] = $s;
        }

        // The same paragraph first, then the same one with its labels filled in
        foreach ($inWritten as $w => $place) {
            $key = $place->kind->value.$place->context;

            if (($waiting[$key] ?? []) !== []) {
                $pairs[$w] = array_shift($waiting[$key]);
            }
        }

        $left = array_merge(...array_values($waiting));
        sort($left);
        $candidates = [];

        foreach (array_diff_key($inWritten, $pairs) as $w => $place) {
            $candidates[$w] = array_values(array_filter($left, static fn (int $s): bool => self::isFilledIn($place, $inShown[$s])));
        }

        $pairs += self::inOrder($candidates);

        $sites = [];

        foreach ($inShown as $s => $place) {
            $w = array_search($s, $pairs, true);
            $sites[] = new self($w === false ? null : $inWritten[$w], $place);
        }

        foreach ($inWritten as $w => $place) {
            if (! isset($pairs[$w])) {
                $sites[] = new self($place, null);
            }
        }

        return $sites;
    }

    /**
     * Pairs the places that may be each other. Those that may be several (two paragraphs that are the same but for their
     * labels) go in the order they are read, when there are as many on each side and that order fits all of them. Any
     * other doubt pairs none: each is shown apart.
     *
     * @param  array<int, list<int>>  $candidates  place as written to the places as shown it may be, all in order
     * @return array<int, int>
     */
    private static function inOrder(array $candidates): array
    {
        $pairs = [];

        while ($candidates !== []) {
            // One place and every other that has a candidate in common with it, directly or through others
            $written = [array_key_first($candidates) => true];
            $shown = [];

            do {
                $known = count($written);
                $shown = array_fill_keys(array_merge(...array_values(array_intersect_key($candidates, $written))), true);
                $written += array_fill_keys(array_keys(array_filter($candidates, static fn (array $may): bool => array_intersect_key($shown, array_flip($may)) !== [])), true);
            } while (count($written) > $known);

            ksort($written);
            ksort($shown);

            if (count($written) === count($shown)) {
                $inOrder = array_combine(array_keys($written), array_keys($shown));

                if (array_all($inOrder, static fn (int $s, int $w): bool => in_array($s, $candidates[$w], true))) {
                    $pairs += $inOrder;
                }
            }

            $candidates = array_diff_key($candidates, $written);
        }

        return $pairs;
    }

    /** What the person is shown: the page as it was, or the text as written when only that says it */
    public function place(): LegalDatumPlace
    {
        return $this->shown ?? $this->written ?? throw new \LogicException('A site has a place.');
    }

    /**
     * Whether the paragraph (or the text of the link) as written, with anything in the place of its labels, is the one
     * shown. Long paragraphs are not compared: they are shown as two sites.
     */
    private static function isFilledIn(LegalDatumPlace $written, LegalDatumPlace $shown): bool
    {
        if ($written->kind !== $shown->kind || $written->match !== $shown->match || ! str_contains($written->before.$written->after.$written->linkText, '{{')) {
            return false;
        }

        foreach ([[$written->before, $shown->before], [$written->after, $shown->after], [(string) $written->linkText, (string) $shown->linkText]] as [$text, $filled]) {
            if (max(mb_strlen($text), mb_strlen($filled)) >= LegalDatumRedaction::CONTEXT) {
                return false;
            }

            $pattern = implode('.*', array_map(static fn (string $part): string => preg_quote($part, '/'), preg_split('/\{\{[^{}]*\}\}/', $text) ?: []));

            if (preg_match('/^'.$pattern.'$/us', $filled) !== 1) {
                return false;
            }
        }

        return true;
    }
}
