<?php

declare(strict_types=1);

namespace App\Http\Rules;

use App\Domain\Text\ParticipantInformation;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The maximum length of «Información para los inscritos» (core#1006), for the panel and the web
 * forms of every module: ParticipantInformation::MAX_LENGTH code points, a line break counting once
 * (browsers send a textarea's breaks as `\r\n`, which Laravel's `max` would count twice).
 */
final class ParticipantInformationLength implements ValidationRule
{
    /**
     * Every rule of the field: optional text within the maximum.
     *
     * @return list<string|ValidationRule>
     */
    public static function rules(): array
    {
        return ['nullable', 'string', new self];
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && ParticipantInformation::length($value) > ParticipantInformation::MAX_LENGTH) {
            $fail('validation.max.string')->translate(['max' => (string) ParticipantInformation::MAX_LENGTH]);
        }
    }
}
