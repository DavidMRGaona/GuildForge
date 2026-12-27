<?php

declare(strict_types=1);

namespace App\Domain\Legal\Text;

use App\Domain\Legal\Enums\LegalDatumPlaceKind;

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

        foreach ($inWritten as $w => $place) {
            $filled = isset($pairs[$w]) ? null : array_find($left, static fn (int $s): bool => self::isFilledIn($place, $inShown[$s]));

            if ($filled !== null) {
                $pairs[$w] = $filled;
                $left = array_values(array_diff($left, [$filled]));
            }
        }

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

    /** What the person is shown: the page as it was, or the text as written when only that says it */
    public function place(): LegalDatumPlace
    {
        return $this->shown ?? $this->written ?? throw new \LogicException('A site has a place.');
    }

    public function kind(): LegalDatumPlaceKind
    {
        return $this->place()->kind;
    }

    /**
     * Whether the paragraph as written, with anything in the place of its labels, is the one shown. Long paragraphs are
     * not compared: they are shown as two sites.
     */
    private static function isFilledIn(LegalDatumPlace $written, LegalDatumPlace $shown): bool
    {
        if ($written->kind !== $shown->kind || $written->match !== $shown->match || ! str_contains($written->before.$written->after, '{{')) {
            return false;
        }

        foreach ([[$written->before, $shown->before], [$written->after, $shown->after]] as [$text, $filled]) {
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
