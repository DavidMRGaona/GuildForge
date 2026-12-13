<?php

declare(strict_types=1);

namespace App\Http\Requests\Messaging;

use App\Domain\Messaging\MessagingRules;
use Illuminate\Foundation\Http\FormRequest;

/**
 * People to add to a free conversation, by their profile addresses.
 */
final class AddPeopleRequest extends FormRequest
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
            'recipients' => ['required', 'array', 'min:1', 'max:'.(MessagingRules::MAX_PARTICIPANTS - 1)],
            'recipients.*' => ['required', 'string', 'max:64'],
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
