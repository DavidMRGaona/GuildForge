<?php

declare(strict_types=1);

namespace App\Http\Requests\Messaging;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The number of the last entry the reader was shown.
 */
final class MarkReadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'through' => ['required', 'integer', 'min:0', 'max:2147483647'],
        ];
    }

    public function through(): int
    {
        return (int) $this->validated('through');
    }
}
