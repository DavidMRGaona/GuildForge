<?php

declare(strict_types=1);

namespace App\Domain\Media\Exceptions;

use App\Domain\Media\UploadedImageRefusal;
use RuntimeException;

/**
 * A public image was not stored (core#1096). It never carries the file's content or name, nor the exception
 * behind it, whose message might quote the file: only its class.
 */
final class UploadedImageRefusedException extends RuntimeException
{
    /**
     * @param  class-string|null  $cause  the class of the exception that stopped the cleaning, for the log
     */
    private function __construct(
        public readonly UploadedImageRefusal $reason,
        public readonly ?int $maxPixels = null,
        public readonly ?string $cause = null,
    ) {
        parent::__construct('The uploaded image was refused: '.$reason->value);
    }

    /**
     * @param  class-string|null  $cause
     */
    public static function unreadable(?string $cause = null): self
    {
        return new self(UploadedImageRefusal::Unreadable, cause: $cause);
    }

    public static function tooManyPixels(int $maxPixels): self
    {
        return new self(UploadedImageRefusal::TooManyPixels, maxPixels: $maxPixels);
    }

    /**
     * What to tell the person who uploaded the image, in the current locale.
     */
    public function userMessage(): string
    {
        return match ($this->reason) {
            UploadedImageRefusal::Unreadable => __('validation.image_unreadable'),
            UploadedImageRefusal::TooManyPixels => __('validation.image_pixels', ['megapixels' => intdiv($this->maxPixels ?? 0, 1_000_000)]),
        };
    }
}
