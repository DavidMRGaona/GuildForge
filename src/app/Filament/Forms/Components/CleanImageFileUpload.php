<?php

declare(strict_types=1);

namespace App\Filament\Forms\Components;

use App\Domain\Media\Exceptions\UploadedImageRefusedException;
use App\Filament\Forms\ImageUploads;
use Filament\Forms\Components\FileUpload;
use Illuminate\Validation\ValidationException;

/**
 * Filament's FileUpload, whose `image()` names the formats the site can clean (core#968) instead of any
 * `image/*`. The container hands it out for every `FileUpload::make()`, core and modules alike, so the
 * browser is told the concrete types: iOS Safari then gives the page a JPEG instead of the camera's HEIC.
 * A field may still set its own list after `image()`; the server keeps it within what the site cleans.
 */
class CleanImageFileUpload extends FileUpload
{
    public function image(): static
    {
        parent::image();
        ImageUploads::images($this);

        return $this;
    }

    /**
     * An image only storing it found out it could not be stored (core#1096) is told on the field, like any
     * other the field's rules refuse.
     */
    public function saveUploadedFiles(): void
    {
        try {
            parent::saveUploadedFiles();
        } catch (UploadedImageRefusedException $refusal) {
            throw ValidationException::withMessages([(string) $this->getStatePath() => $refusal->userMessage()]);
        }
    }
}
