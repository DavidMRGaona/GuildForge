<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Domain\ValueObjects\HexColor;
use App\Http\Rules\HexColourFormat;
use Filament\Forms\Components\ColorPicker;

/**
 * Colour fields that take only hexadecimal colours and store them all alike, as #RRGGBB (core#1119): what
 * paints them does not read the short form, and one stored without its # must not block the whole form.
 */
final class HexColours
{
    public static function only(ColorPicker $picker): ColorPicker
    {
        return $picker
            ->rule(new HexColourFormat)
            ->dehydrateStateUsing(static fn (?string $state): ?string => HexColor::tryFrom((string) $state)->value ?? $state);
    }
}
