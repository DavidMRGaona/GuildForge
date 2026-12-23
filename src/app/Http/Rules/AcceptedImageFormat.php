<?php

declare(strict_types=1);

namespace App\Http\Rules;

use App\Domain\Media\UploadedImageFormats;
use Closure;
use finfo;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use SplFileInfo;
use Throwable;

/**
 * An uploaded image in one of the formats the site can clean (core#968, UploadedImageFormats). The type
 * is read from the file's bytes, never from its name or the type the browser claims, so a HEIC photo
 * named «foto.jpg» is refused all the same, with a message naming the formats taken.
 *
 * An image of an accepted format that could not be stored (no picture that can be read, too many pixels) is
 * refused too, with its own message (core#1096, StorableImage).
 *
 * With $onlyImages a file that is not an image at all is left to the field's other rules: that is how
 * the panel guards fields that take any image (`FileUpload::image()`) without touching other uploads.
 */
final readonly class AcceptedImageFormat implements ValidationRule
{
    /** What a type detector answers for an SVG it cannot tell from other XML or text */
    private const array INCONCLUSIVE_TEXT_TYPES = ['text/plain', 'text/xml', 'application/xml'];

    /**
     * An SVG document: an optional UTF-8 byte order mark, XML prolog, processing instructions, comments
     * and doctype (with its internal subset), then the root element `svg`. Read as bytes, never as UTF-8:
     * the document may be in another encoding, or cut in the middle of a character by the read
     */
    private const string SVG_ROOT = '/\A(?:\xEF\xBB\xBF)?(?:\s+|<\?.*?\?>|<!--.*?-->|<!DOCTYPE\s[^\[>]*(?:\[.*?\])?\s*>)*<svg[\s>\/]/s';

    /** Bytes read to find the root element */
    private const int SVG_READ_BYTES = 65536;

    /**
     * @param  list<string>  $formats  one of the UploadedImageFormats lists
     */
    public function __construct(
        private array $formats = UploadedImageFormats::IMAGES,
        private bool $onlyImages = false,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $path = $value instanceof SplFileInfo ? $this->readablePathOf($value) : null;
        $detected = $value instanceof SplFileInfo ? $this->typeOf($value, $path) : null;
        $type = $detected !== null && $path !== null ? $this->refined($detected, $path) : $detected;

        // A file a detector calls SVG but that is not one is refused even where other files are left alone
        $notAnImage = $type === null || (! str_starts_with($type, 'image/') && $detected !== 'image/svg+xml');

        if ($this->onlyImages && $notAnImage) {
            return;
        }

        if ($type === null || ! UploadedImageFormats::accepts($this->formats, $type)) {
            $fail(self::message($this->formats));

            return;
        }

        (new StorableImage)->validate($attribute, $value, $fail);
    }

    /**
     * The message for an image in another format: which formats are taken.
     *
     * @param  list<string>  $formats
     */
    public static function message(array $formats): string
    {
        $names = UploadedImageFormats::names($formats);

        // A field whose list holds no format the site cleans (only HEIC, say) takes no image at all
        return $names === []
            ? __('validation.image_format_none')
            : __('validation.image_format', ['formats' => implode(', ', $names)]);
    }

    private function readablePathOf(SplFileInfo $file): ?string
    {
        $path = $file->getRealPath();

        return is_string($path) && is_file($path) && is_readable($path) ? $path : null;
    }

    /**
     * The MIME type of the file's bytes; null when it cannot be read.
     */
    private function typeOf(SplFileInfo $file, ?string $path): ?string
    {
        if ($path !== null) {
            $type = (new finfo(FILEINFO_MIME_TYPE))->file($path);

            return is_string($type) ? strtolower($type) : null;
        }

        // A file on a remote disk (Livewire's temporary uploads may live there): its disk reads the type
        // from its contents too
        if ($file instanceof UploadedFile) {
            try {
                return strtolower((string) $file->getMimeType());
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * An SVG is a document whose root element is `svg`. One with a comment or a doctype first may be read
     * as plain XML or text, and a type detector may call SVG any XML holding an `<svg>`: in both cases the
     * root element decides. A page that merely holds an `<svg>` is never one.
     */
    private function refined(string $type, string $path): string
    {
        $claimsSvg = $type === 'image/svg+xml';

        if (! $claimsSvg && ! in_array($type, self::INCONCLUSIVE_TEXT_TYPES, true)) {
            return $type;
        }

        $start = (string) file_get_contents($path, length: self::SVG_READ_BYTES);
        $isSvg = preg_match(self::SVG_ROOT, $start);

        if ($isSvg === 1) {
            return 'image/svg+xml';
        }

        // The expression could not run (backtracking limit): the detector's answer stands
        if ($isSvg === false) {
            return $type;
        }

        return $claimsSvg ? 'application/xml' : $type;
    }
}
