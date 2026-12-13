<?php

declare(strict_types=1);

namespace App\Http\Requests\Messaging;

use App\Domain\Messaging\MessagingRules;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A new free conversation: people by their profile addresses, an optional title and the first
 * message. The exact limits (characters, people) are the domain's; these only bound the input.
 */
final class StoreConversationRequest extends FormRequest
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
            'title' => ['nullable', 'string', 'max:1000'],
            'recipients' => ['required', 'array', 'min:1', 'max:'.(MessagingRules::MAX_PARTICIPANTS - 1)],
            'recipients.*' => ['required', 'string', 'max:64'],
            'body' => ['required', 'string', 'max:20000'],
        ];
    }

    /**
     * @return list<string>
     */
    public function handles(): array
    {
        /** @var list<string> $handles */
        $handles = array_values(array_map(strval(...), (array) $this->validated('recipients')));

        return $handles;
    }
}
