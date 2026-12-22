<?php

declare(strict_types=1);

namespace App\Http\Rules;

use App\Application\Media\Services\UploadedImageCheckInterface;
use App\Domain\Media\Exceptions\UploadedImageRefusedException;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * An uploaded image the site can store (core#1096): it holds a picture that can be read and cleaned, within
 * the limits of pixels. It says nothing about the format: AcceptedImageFormat asks it once the format is one
 * of the field's, and a field with its own rules for the format adds it after them.
 */
final readonly class StorableImage implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Through the upload's own disk: Livewire's temporary files may live on a remote one
        $contents = $value instanceof UploadedFile ? $value->get() : null;

        if (! is_string($contents)) {
            return;
        }

        try {
            resolve(UploadedImageCheckInterface::class)->check($contents);
        } catch (UploadedImageRefusedException $e) {
            $fail($e->userMessage());
        }
    }
}
