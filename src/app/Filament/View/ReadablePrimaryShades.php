<?php

declare(strict_types=1);

namespace App\Filament\View;

use App\Domain\ValueObjects\HexColor;
use App\Domain\ValueObjects\NeutralPalette;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentColor;

/**
 * The shades of the primary colour Filament writes text, focus rings and marks with, moved just enough to
 * read whatever the site's colour (core#1118). Filament uses fixed ones, 600 and 700 on the light panel, 400
 * and 500 on the dark one, which suit a mid colour: with a dark one the active tab stayed at 3.6:1 and the
 * ring of a field at 2:1. The shades that already read are left alone.
 *
 * What is filled with the colour keeps the palette as it is: the shade of a button was chosen with its label
 * (ReadableButtonComponent), and that of a toggle, with its white knob.
 */
final class ReadablePrimaryShades
{
    private const array LIGHT_SHADES = [600, 700];

    /** The lightest thing text lies on: the current page of a paginator, white at 5 % twice over the surface. */
    private const string DARK_MARKED_SURFACE = '#3E3C3A';

    private const string FILLED = ':root :is(.fi-btn:not(.fi-outlined),.fi-toggle).fi-color-primary';

    public static function style(): string
    {
        /** @var array<int, string> $palette */
        $palette = FilamentColor::getColor('primary') ?? Color::Amber;
        $neutral = array_map(static fn (string $hex): HexColor => new HexColor($hex), NeutralPalette::SHADES);

        $light = [];

        foreach (self::LIGHT_SHADES as $shade) {
            $light += self::moved($palette, $shade, [new HexColor('#FFFFFF'), $neutral[50], $neutral[100]], lighten: false);
        }

        $dark = self::moved($palette, 400, [$neutral[800], $neutral[900], new HexColor(self::DARK_MARKED_SURFACE)], lighten: true)
            // Also behind the white mark of a checkbox, so no lighter than its text needs on a surface
            + self::moved($palette, 500, [$neutral[900]], lighten: true);

        $kept = array_intersect_key($palette, $light + $dark);

        return $kept === [] ? '' : '<style>'
            .self::rule(':root:not(.dark)', '--primary-', $light)
            .self::rule(':root.dark', '--primary-', $dark)
            .self::rule(self::FILLED, '--color-', $kept)
            .'</style>';
    }

    /**
     * @param  array<int, string>  $palette
     * @param  list<HexColor>  $backgrounds
     * @return array<int, string> the shade and its new colour, or nothing when it already reads
     */
    private static function moved(array $palette, int $shade, array $backgrounds, bool $lighten): array
    {
        $colour = new HexColor(Color::convertToHex($palette[$shade]));
        $readable = $colour->readableOn($backgrounds, $lighten);

        return $readable->equals($colour) ? [] : [$shade => $readable->value];
    }

    /**
     * @param  array<int, string>  $colours
     */
    private static function rule(string $selector, string $prefix, array $colours): string
    {
        if ($colours === []) {
            return '';
        }

        $css = '';

        foreach ($colours as $shade => $colour) {
            $css .= "{$prefix}{$shade}:{$colour};";
        }

        return "{$selector}{{$css}}";
    }
}
