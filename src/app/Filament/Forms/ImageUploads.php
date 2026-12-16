<?php

declare(strict_types=1);

namespace App\Filament\Forms;

use App\Domain\Media\UploadedImageFormats;
use App\Http\Rules\AcceptedImageFormat;
use Filament\Forms\Components\FileUpload;

/**
 * Image upload fields take only the formats the site can clean (core#968). images(), logos() and
 * favicons() set what the browser offers and the message saying which formats are taken; call them
 * instead of `image()` or `acceptedFileTypes()`, after them if both are kept, and after `avatar()`
 * (it calls `image()`: the core's own under the container binding, Filament's any `image/*` on a
 * subclass the binding does not reach). Messages already set on the field (MediaLibraryPicker::attachTo()'s
 * among them) are kept as they are, before or after.
 *
 * Whatever a field accepts, guard() keeps it within what the site cleans: it runs on every FileUpload,
 * reads each uploaded image's type from its bytes and refuses any image outside the field's list or
 * outside UploadedImageFormats::ANYWHERE. Filament's own `image()` names the concrete types too
 * (CleanImageFileUpload), so module fields need nothing to get either.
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
            // Filament's own rule for acceptedFileTypes() says what guard() says. The messages already set
            // are read as stored, never evaluated: a closure among them runs only when validating
            ->validationMessages([
                ...(fn (): array => $this->validationMessages)->call($field),
                // Read when validating: a field may set its own list after image() set this one
                'mimetypes' => static fn (FileUpload $component): string => AcceptedImageFormat::message(self::formatsOf($component) ?? $formats),
            ]);
    }

    /**
     * The server's check, registered for every FileUpload: it acts only on a field that accepts images,
     * and leaves alone the files that are not images (a field taking images and PDFs).
     */
    public static function guard(FileUpload $field): FileUpload
    {
        return $field->rule(
            static fn (FileUpload $component): AcceptedImageFormat => new AcceptedImageFormat(self::formatsOf($component) ?? [], onlyImages: true),
            static fn (FileUpload $component): bool => self::formatsOf($component) !== null,
        );
    }

    /**
     * The image formats a field takes, within what the site cleans; null when it takes no image.
     *
     * @return list<string>|null
     */
    public static function formatsOf(FileUpload $field): ?array
    {
        $images = array_values(array_filter(
            array_map(static fn (string $type): string => strtolower(trim($type)), $field->getAcceptedFileTypes() ?? []),
            static fn (string $type): bool => str_starts_with($type, 'image/'),
        ));

        if ($images === []) {
            return null;
        }

        if (in_array('image/*', $images, true)) {
            return UploadedImageFormats::IMAGES;
        }

        return array_values(array_intersect($images, UploadedImageFormats::ANYWHERE));
    }
}
