<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Filament\Forms\RichEditor\EditorImages;
use App\Http\Rules\AcceptedImageFormat;
use Illuminate\Foundation\Http\FormRequest;

final class EditorImageUploadRequest extends FormRequest
{
    /** The controller decides who may upload */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string|AcceptedImageFormat>>
     */
    public function rules(): array
    {
        return [
            // Real content type, not the name: no SVG (scripts) nor formats the site cannot clean (core#968), same types and size as the panel editor
            'image' => ['required', 'file', new AcceptedImageFormat(EditorImages::ACCEPTED_TYPES), 'max:'.EditorImages::MAX_SIZE],
        ];
    }
}
