<?php

declare(strict_types=1);

namespace App\Http\Requests\Messaging;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A message in a conversation; MessageBody decides what is kept.
 */
final class PostMessageRequest extends FormRequest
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
            'body' => ['required', 'string', 'max:20000'],
            // The last entry the page shows: what came after it is sent back with the new message
            'despues' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
        ];
    }

    public function shownThrough(): ?int
    {
        $after = $this->validated('despues');

        return $after === null ? null : (int) $after;
    }

    public function body(): string
    {
        return (string) $this->validated('body');
    }
}
