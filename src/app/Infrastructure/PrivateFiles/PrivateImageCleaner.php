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
 * uploads, which are stored as they came when they cannot be cleaned, it fails closed: an image is refused
 * unless its whole structure is understood (PrivateImageStructure) before cleaning it and, once clean,
 * nothing but the picture and its colour profile is left.
 *
 * It is not resized, so the small print of a receipt stays readable. Only a still photo stored turned is
 * decoded; that takes some 30 bytes of memory per pixel, hence PrivateFileRules::MAX_TURNED_PIXELS, checked
 * before decoding. An animated image keeps its frames and is never turned.
 */
final readonly class PrivateImageCleaner
{
    public function __construct(
        private ImageMetadataStripper $metadata = new ImageMetadataStripper,
        private PrivateImageStructure $structure = new PrivateImageStructure,
    ) {}

    /**
     * @param  PrivateFileKind  $kind  what the detector said the file is: one of the images
     * @param  int  $maxBytes  the module's maximum: a photo encoded again may weigh more than it did
     *
     * @throws PrivateFileRefusedException unreadable or not understood, too many pixels to be turned, too large once upright
     */
    public function clean(string $path, PrivateFileKind $kind, int $maxBytes): string
    {
        $contents = @file_get_contents($path);
        $size = is_string($contents) ? $this->structure->sizeOf($contents, $kind) : null;

        if (! is_string($contents) || $size === null) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::Unreadable);
        }

        if ($size[0] * $size[1] > PrivateFileRules::MAX_TURNED_PIXELS && $this->metadata->mustDecode($contents)) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::TooManyPixels);
        }

        try {
            $clean = $this->structure->withShortAdobeSegments($this->metadata->clean($contents), $kind);
        } catch (Throwable $e) {
            // Only the class: a message might quote the file
            Log::warning('[PrivateFiles] An image could not be cleaned and was refused.', [
                'kind' => $kind->value,
                'bytes' => strlen($contents),
                'exception' => $e::class,
            ]);

            throw new PrivateFileRefusedException(PrivateFileRefusal::Unreadable);
        }

        $cleanSize = $this->structure->sizeOfPicture($clean, $kind);

        if ($cleanSize !== $size && $cleanSize !== array_reverse($size)) {
            Log::warning('[PrivateFiles] An image was refused: something but the picture was left after cleaning it.', [
                'kind' => $kind->value,
                'bytes' => strlen($contents),
            ]);

            throw new PrivateFileRefusedException(PrivateFileRefusal::Unreadable);
        }

        // Taking metadata away only makes a file smaller: it grew because it was encoded again
        if (strlen($clean) > $maxBytes) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::TooLargeOnceUpright, maxBytes: $maxBytes);
        }

        return $clean;
    }
}
