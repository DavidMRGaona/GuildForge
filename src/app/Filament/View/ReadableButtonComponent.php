<?php

declare(strict_types=1);

namespace App\Filament\View;

use App\Domain\ValueObjects\HexColor;
use Filament\Support\Colors\Color;
use Filament\Support\View\Components\ButtonComponent;

/**
 * Filament's filled buttons with a label that always reads (core#1100). When no shade of the colour reads
 * on the background, Filament settles for white without checking it (with the site's default colour, the
 * dark panel's main button stayed at 3.87:1), and it measures the rest with an approximate luminance. Here
 * a pair below WCAG AA takes a darker label, when the label was dark, or else white on the next darker
 * shade of the same colour where it reads. Pairs that already did keep their shades.
 */
final class ReadableButtonComponent extends ButtonComponent
{
    /** Filament's code for a white label. */
    private const int WHITE = 0;

    /**
     * @param  array<int, string>  $color
     * @return array<string, int>
     */
    public function getColorMap(array $color): array
    {
        $map = parent::getColorMap($color);

        // An outlined button has no background of its own: its text is checked by Filament
        if ($this->isOutlined) {
            return $map;
        }

        ksort($color);

        foreach (['', 'dark:'] as $scheme) {
            $background = $map["{$scheme}bg"];
            $label = $map["{$scheme}text"];

            if (! $this->reads($color, $label, $background)) {
                [$background, $label] = $this->readable($color, $label, $background);
            }

            $hover = $map["{$scheme}hover:bg"];
            $hoverLabel = $map["{$scheme}hover:text"];

            // The button must change under the pointer, and never by swapping a light label for a dark one
            if ($hover === $background || $this->isLight($hoverLabel) !== $this->isLight($label) || ! $this->reads($color, $hoverLabel, $hover)) {
                $hover = $this->neighbour($color, $background, darker: $this->isLight($label)) ?? $background;
                $hoverLabel = $label;
            }

            $map = [
                ...$map,
                "{$scheme}bg" => $background,
                "{$scheme}text" => $label,
                "{$scheme}hover:bg" => $hover,
                "{$scheme}hover:text" => $hoverLabel,
            ];
        }

        return $map;
    }

    /**
     * The nearest pair that reads: a darker label when it was dark already, otherwise white on the next
     * darker background where it reads.
     *
     * @param  array<int, string>  $color
     * @return array{int, int} the background and its label
     */
    private function readable(array $color, int $label, int $background): array
    {
        if (! $this->isLight($label)) {
            for ($darker = $label; $darker !== null; $darker = $this->neighbour($color, $darker, darker: true)) {
                if ($this->reads($color, $darker, $background)) {
                    return [$background, $darker];
                }
            }
        }

        while (! $this->reads($color, self::WHITE, $background) && ($darker = $this->neighbour($color, $background, darker: true)) !== null) {
            $background = $darker;
        }

        return [$background, self::WHITE];
    }

    /**
     * White and the lightest shade are the light labels Filament uses; the others are 800 and darker.
     */
    private function isLight(int $label): bool
    {
        return $label <= 50;
    }

    /**
     * @param  array<int, string>  $color
     */
    private function reads(array $color, int $label, int $background): bool
    {
        $text = $label === self::WHITE ? '#FFFFFF' : Color::convertToHex($color[$label]);

        return (new HexColor($text))->meetsWcagAA(new HexColor(Color::convertToHex($color[$background])));
    }

    /**
     * @param  array<int, string>  $color
     */
    private function neighbour(array $color, int $shade, bool $darker): ?int
    {
        $shades = array_keys($color);
        $index = array_search($shade, $shades, true);

        return $index === false ? null : $shades[$index + ($darker ? 1 : -1)] ?? null;
    }
}
