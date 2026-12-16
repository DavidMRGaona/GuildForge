<?php

declare(strict_types=1);

namespace App\Filament\Forms;

use App\Domain\Media\UploadedImageFormats;
use App\Http\Rules\AcceptedImageFormat;
use Filament\Forms\Components\FileUpload;

/**
 * Image upload fields take only the formats the site can clean (core#968): what the browser offers
 * (`acceptedFileTypes`), what the server takes (read from the bytes) and the message saying which
 * formats are taken, set at once. Call it instead of `image()` or `acceptedFileTypes()`, after them if
 * both are kept.
 *
 * A field left with Filament's own `image()` (any `image/*`, as modules write them) is guarded too:
 * guard() runs on every FileUpload and refuses there any image but JPEG, PNG, WebP and GIF.
 */
final class ImageUploads
{
    /**
     * Any image field: JPEG, PNG, WebP and GIF.
     */
    public static function images(FileUpload $field): FileUpload
    {
        return self::accept($field, UploadedImageFormats::IMAGES);
    }

    /**
     * Logos: any image and SVG.
     */
    public static function logos(FileUpload $field): FileUpload
    {
        return self::accept($field, UploadedImageFormats::LOGOS);
    }

    /**
     * Favicons: PNG, ICO and SVG.
     */
    public static function favicons(FileUpload $field): FileUpload
    {
        return self::accept($field, UploadedImageFormats::FAVICONS);
    }

    /**
     * @param  list<string>  $formats  one of the UploadedImageFormats lists
     */
    public static function accept(FileUpload $field, array $formats): FileUpload
    {
        return $field
            ->acceptedFileTypes($formats)
            ->rule(new AcceptedImageFormat($formats))
            // Filament's own rule for acceptedFileTypes() says the same
            ->validationMessages([...$field->getValidationMessages(), 'mimetypes' => AcceptedImageFormat::message($formats)]);
    }

    /**
     * The safety net for fields that take any image (`image()`): registered for every FileUpload, it
     * acts only while the field accepts `image/*`, and leaves alone files that are not images.
     */
    public static function guard(FileUpload $field): FileUpload
    {
        return $field->rule(
            new AcceptedImageFormat(UploadedImageFormats::IMAGES, onlyImages: true),
            static fn (FileUpload $component): bool => in_array('image/*', $component->getAcceptedFileTypes() ?? [], true),
        );
    }
}
