<?php

declare(strict_types=1);

namespace App\Infrastructure\PrivateFiles;

use App\Domain\PrivateFiles\Exceptions\PrivateFileRefusedException;
use App\Domain\PrivateFiles\PrivateFileKind;
use App\Domain\PrivateFiles\PrivateFileRefusal;
use App\Domain\PrivateFiles\PrivateFileRules;
use App\Infrastructure\Images\ImageMetadataStripper;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * An image as the private file store keeps it (core#1025): upright and without EXIF (GPS included), IPTC,
 * XMP, comments or thumbnails, through the same cleaning as every other upload (core#962). Unlike public
 * uploads, which are stored as they came when they cannot be cleaned, it fails closed: an image that cannot
 * be read or cleaned is refused.
 *
 * It is not resized, so the small print of a receipt stays readable. Only a photo stored turned, or whose
 * structure cannot be followed, is decoded; that takes some 30 bytes of memory per pixel, hence
 * PrivateFileRules::MAX_TURNED_PIXELS, checked before decoding.
 */
final readonly class PrivateImageCleaner
{
    public function __construct(
        private ImageMetadataStripper $metadata = new ImageMetadataStripper,
    ) {}

    /**
     * @param  PrivateFileKind  $kind  what the detector said the file is: one of the images
     * @param  int  $maxBytes  the module's maximum: a photo encoded again may weigh more than it did
     *
     * @throws PrivateFileRefusedException unreadable, too many pixels to be turned, too large once clean
     */
    public function clean(string $path, PrivateFileKind $kind, int $maxBytes): string
    {
        $contents = @file_get_contents($path);
        $pixels = is_string($contents) ? $this->pixels($contents, $kind) : null;

        if (! is_string($contents) || $pixels === null) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::Unreadable);
        }

        if ($pixels > PrivateFileRules::MAX_TURNED_PIXELS && $this->metadata->mustDecode($contents)) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::TooManyPixels);
        }

        try {
            $clean = $this->metadata->clean($contents);
        } catch (Throwable $e) {
            // Only the class: a message might quote the file
            Log::warning('[PrivateFiles] An image could not be cleaned and was refused.', [
                'kind' => $kind->value,
                'bytes' => strlen($contents),
                'exception' => $e::class,
            ]);

            throw new PrivateFileRefusedException(PrivateFileRefusal::Unreadable);
        }

        if ($this->pixels($clean, $kind) === null) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::Unreadable);
        }

        if (strlen($clean) > $maxBytes) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::TooLarge, maxBytes: $maxBytes);
        }

        return $clean;
    }

    /**
     * Pixels the image's header declares; null when it is not a picture of that kind. The metadata reader
     * hands back as they are bytes that merely start like an image, so it cannot tell.
     */
    private function pixels(string $contents, PrivateFileKind $kind): ?int
    {
        $size = @getimagesizefromstring($contents);

        if ($size === false || $size['mime'] !== $kind->mimeType() || $size[0] < 1 || $size[1] < 1) {
            return null;
        }

        return $size[0] * $size[1];
    }
}
