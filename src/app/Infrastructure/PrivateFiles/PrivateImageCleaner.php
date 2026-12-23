<?php

declare(strict_types=1);

namespace App\Infrastructure\PrivateFiles;

use App\Domain\PrivateFiles\Exceptions\PrivateFileRefusedException;
use App\Domain\PrivateFiles\PrivateFileKind;
use App\Domain\PrivateFiles\PrivateFileRefusal;
use App\Domain\PrivateFiles\PrivateFileRules;
use App\Infrastructure\Images\ImageMetadataStripper;
use App\Infrastructure\Images\ImageStructure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * An image as the private file store keeps it (core#1025): upright and without EXIF (GPS included), IPTC,
 * XMP, comments or thumbnails, through the same cleaning as every other upload (core#962). It is stricter
 * than public uploads, which are encoded again when something in them is not understood (core#1096): here an
 * image is refused unless its whole structure is understood (ImageStructure) before cleaning it and, once
 * clean, nothing but the picture and its colour profile is left.
 *
 * It is not resized, so the small print of a receipt stays readable. Only a still photo stored turned is
 * decoded; that takes some 30 bytes of memory per pixel, hence PrivateFileRules::MAX_TURNED_PIXELS, checked
 * before decoding. An animated image keeps its frames and is never turned.
 */
final readonly class PrivateImageCleaner
{
    public function __construct(
        private ImageMetadataStripper $metadata = new ImageMetadataStripper,
        private ImageStructure $structure = new ImageStructure,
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

        if (! is_string($contents)) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::Unreadable);
        }

        $size = $this->structure->sizeOf($contents, $kind->mimeType());

        if ($size === null) {
            throw $this->unreadable('it is damaged or something in it is not understood', $contents, $kind);
        }

        if ($size[0] * $size[1] > PrivateFileRules::MAX_TURNED_PIXELS && $this->metadata->mustDecode($contents)) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::TooManyPixels);
        }

        try {
            $clean = $this->structure->withShortAdobeSegments($this->metadata->clean($contents), $kind->mimeType());
        } catch (Throwable $e) {
            throw $this->unreadable('it could not be cleaned', $contents, $kind, $e);
        }

        $cleanSize = $this->structure->sizeOfPicture($clean, $kind->mimeType());

        if ($cleanSize !== $size && $cleanSize !== array_reverse($size)) {
            throw $this->unreadable('something but the picture was left after cleaning it', $contents, $kind);
        }

        // Taking metadata away only makes a file smaller: it grew because it was encoded again
        if (strlen($clean) > $maxBytes) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::TooLargeOnceUpright, maxBytes: $maxBytes);
        }

        return $clean;
    }

    /**
     * The refusal of an image that cannot be stored safely, with a warning that says its kind and size, and
     * an exception only by its class: a message might quote the file.
     */
    private function unreadable(string $reason, string $contents, PrivateFileKind $kind, ?Throwable $e = null): PrivateFileRefusedException
    {
        Log::warning('[PrivateFiles] An image was refused: '.$reason.'.', [
            'kind' => $kind->value,
            'bytes' => strlen($contents),
            ...($e instanceof Throwable ? ['exception' => $e::class] : []),
        ]);

        return new PrivateFileRefusedException(PrivateFileRefusal::UnreadableImage);
    }
}
