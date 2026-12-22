<?php

declare(strict_types=1);

namespace App\Filament\View;

use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentColor;
use Filament\Support\View\Components\ButtonComponent;

/**
 * The colours of the panel's main button as CSS variables, for whatever the panel theme fills with the
 * primary colour without being a Filament button: the action buttons of the help guides, the badge of the
 * notifications bell (core#1108). The shades are chosen by ReadableButtonComponent, so their text always reads.
 */
final class PrimaryFill
{
    private const array VARIABLES = [
        'bg' => '--panel-fill-bg',
        'text' => '--panel-fill-text',
        'hover:bg' => '--panel-fill-hover-bg',
        'hover:text' => '--panel-fill-hover-text',
    ];

    public static function style(): string
    {
        /** @var array<int, string> $palette */
        $palette = FilamentColor::getColor('primary') ?? Color::Amber;
        $map = ButtonComponent::make()->getColorMap($palette);

        return '<style>:root{'.self::declarations($map, '').'}:root.dark{'.self::declarations($map, 'dark:').'}</style>';
    }

    /**
     * @param  array<string, int>  $map
     */
    private static function declarations(array $map, string $scheme): string
    {
        $css = '';

        foreach (self::VARIABLES as $key => $variable) {
            $shade = $map[$scheme.$key];
            // 0 is Filament's code for white
            $css .= $variable.':'.($shade === 0 ? '#fff' : "var(--primary-{$shade})").';';
        }

        return $css;
    }
}
