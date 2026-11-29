<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Illuminate\Contracts\Support\Htmlable;

/**
 * A Filament label as plain text. Since Filament 5.11, navigation and group labels may be
 * Htmlable, which a string cast does not cover; menus, option lists and comparisons need text.
 */
final class PlainLabel
{
    public static function of(string|Htmlable|null $label): string
    {
        if ($label instanceof Htmlable) {
            return strip_tags($label->toHtml());
        }

        return $label ?? '';
    }
}
