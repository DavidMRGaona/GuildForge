<?php

declare(strict_types=1);

namespace App\Http\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A colour written as #RGB or #RRGGBB (core#1119). Laravel's `hex_color` also takes colours with
 * transparency, which no palette can be made from.
 */
final readonly class HexColourFormat implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match('/\A#(?:[0-9A-Fa-f]{3}){1,2}\z/', $value) !== 1) {
            $fail(__('validation.hex_colour'));
        }
    }
}
