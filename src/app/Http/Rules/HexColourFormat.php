<?php

declare(strict_types=1);

namespace App\Http\Rules;

use App\Domain\ValueObjects\HexColor;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A hexadecimal colour the theme can read (core#1119). Laravel's `hex_color` also takes colours with
 * transparency, which no palette can be made from.
 */
final readonly class HexColourFormat implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! HexColor::tryFrom($value) instanceof HexColor) {
            $fail(__('validation.hex_colour'));
        }
    }
}
