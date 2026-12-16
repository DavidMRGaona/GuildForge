<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Domain\Media\UploadedImageFormats;
use App\Domain\Profiles\PublicName;
use App\Http\Rules\AcceptedImageFormat;
use App\Http\Rules\PublicNameIsFilled;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateProfileRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            // The avatar may come alone (the profile header), so a pending email change is not touched
            'name' => ['required_without:avatar', 'string', 'max:255'],
            // Can change, never go back to empty (core#855); the avatar alone leaves it as it is
            'display_name' => ['required_with:name', 'string', 'max:'.PublicName::MAX_LENGTH, new PublicNameIsFilled],
            'email' => [
                'required_with:name',
                'string',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($this->user()?->id),
            ],
            // Read from the bytes: only formats whose metadata the site removes, plus GIF (core#968)
            'avatar' => ['nullable', 'file', new AcceptedImageFormat(UploadedImageFormats::IMAGES), 'max:2048'],
        ];
    }
}
