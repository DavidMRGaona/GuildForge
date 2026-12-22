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
 * a label below WCAG AA turns white, on the next darker shade of the same colour where white reads.
 * Buttons that already did keep their shades.
 */
final class ReadableButtonComponent extends ButtonComponent
{
    private const string WHITE = '#FFFFFF';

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
            $map = $this->darken($map, $color, "{$scheme}bg", "{$scheme}text");
            $map = $this->darken($map, $color, "{$scheme}hover:bg", "{$scheme}hover:text");

            // Moving either must not leave the button without a change under the pointer
            if ($map["{$scheme}hover:bg"] === $map["{$scheme}bg"] && ($next = $this->nextDarker($color, $map["{$scheme}bg"])) !== null) {
                $map = [...$map, "{$scheme}hover:bg" => $next, "{$scheme}hover:text" => 0];
            }
        }

        return $map;
    }

    /**
     * @param  array<string, int>  $map
     * @param  array<int, string>  $color
     * @return array<string, int>
     */
    private function darken(array $map, array $color, string $background, string $text): array
    {
        $shade = $map[$background];

        if ($this->reads($map[$text] === 0 ? self::WHITE : $color[$map[$text]], $color[$shade])) {
            return $map;
        }

        while (! $this->reads(self::WHITE, $color[$shade]) && ($darker = $this->nextDarker($color, $shade)) !== null) {
            $shade = $darker;
        }

        return [...$map, $background => $shade, $text => 0];
    }

    private function reads(string $label, string $background): bool
    {
        return (new HexColor(Color::convertToHex($label)))->meetsWcagAA(new HexColor(Color::convertToHex($background)));
    }

    /**
     * @param  array<int, string>  $color  Sorted from the lightest shade.
     */
    private function nextDarker(array $color, int $shade): ?int
    {
        return array_find(array_keys($color), static fn (int $candidate): bool => $candidate > $shade);
    }
}
