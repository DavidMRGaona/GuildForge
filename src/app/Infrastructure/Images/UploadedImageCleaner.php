<?php

declare(strict_types=1);

namespace App\Infrastructure\Images;

use App\Application\Media\Services\UploadedImageCheckInterface;
use App\Domain\Media\Exceptions\UploadedImageRefusedException;
use App\Domain\Media\UploadedImageRules;
use Imagick;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\Interfaces\DriverInterface;
use Throwable;

/**
 * A public image as the site stores it (core#1096): upright, with its picture and colour profile and nothing
 * else, or refused. It never hands back an image it could not clean.
 *
 * The metadata is cut out of the file (ImageMetadataStripper) and what is left is read strictly
 * (ImageStructure). When something in it is not understood, a still image is encoded again, which leaves only
 * what the decoder read of the picture, and read strictly once more. An animation would lose its frames that
 * way, so it is refused.
 *
 * Only JPEG, PNG and WebP are cleaned. A GIF is only checked to hold a picture within the limits, and any
 * other file (SVG, ICO…) is left as it is.
 */
final readonly class UploadedImageCleaner implements UploadedImageCheckInterface
{
    private DriverInterface $driver;

    private ImageMetadataStripper $metadata;

    public function __construct(
        ?DriverInterface $driver = null,
        ?ImageMetadataStripper $metadata = null,
        private AnimatedImageDetector $animation = new AnimatedImageDetector,
        private ImageStructure $structure = new ImageStructure,
    ) {
        $this->driver = $driver ?? (extension_loaded('imagick') ? new ImagickDriver : new GdDriver);
        $this->metadata = $metadata ?? new ImageMetadataStripper($this->driver, $animation);
    }

    public function check(string $contents): void
    {
        $this->assertWithinLimits($contents);
        $mimeType = $this->typeOf($contents);

        if ($mimeType === null || $mimeType === 'image/gif') {
            return;
        }

        if (! $this->metadata->mustDecode($contents)) {
            if ($this->cut($contents, $mimeType) !== null) {
                return;
            }
        } elseif ($this->structure->sizeOf($contents, $mimeType) !== null) {
            // A whole photo stored turned: it is decoded when it is stored, not twice
            return;
        }

        // A large JPEG with something odd is decoded reduced when it is stored, which says then if it can be
        if ($this->pixelsOf($contents) <= UploadedImageRules::MAX_PIXELS) {
            $this->clean($contents);
        }
    }

    /**
     * The image clean, the very same string when it already was or when its type is not cleaned.
     *
     * @throws UploadedImageRefusedException
     */
    public function clean(string $contents): string
    {
        $mimeType = $this->typeOf($contents);

        if ($mimeType === null || $mimeType === 'image/gif') {
            return $contents;
        }

        if (! $this->metadata->mustDecode($contents)) {
            $clean = $this->cut($contents, $mimeType);

            if ($clean !== null) {
                return $clean;
            }

            if ($this->animation->isAnimated($contents)) {
                throw UploadedImageRefusedException::unreadable();
            }
        }

        if ($this->pixelsOf($contents) > UploadedImageRules::MAX_PIXELS) {
            throw UploadedImageRefusedException::tooManyPixels(UploadedImageRules::MAX_PIXELS);
        }

        try {
            $clean = $this->onlyPicture($this->metadata->encodeAgain($contents));
        } catch (Throwable $e) {
            throw UploadedImageRefusedException::unreadable($e::class);
        }

        return $clean ?? throw UploadedImageRefusedException::unreadable();
    }

    /**
     * An image that holds its picture and colour profile and nothing else; null when anything else is in
     * it. A type that is not cleaned is handed back as it is.
     */
    public function onlyPicture(string $contents): ?string
    {
        $mimeType = $this->typeOf($contents);

        if ($mimeType === null || $mimeType === 'image/gif') {
            return $contents;
        }

        $contents = $this->structure->withShortAdobeSegments($contents, $mimeType);

        return $this->structure->sizeOfPicture($contents, $mimeType) !== null ? $contents : null;
    }

    /**
     * That an image the site cleans, or a GIF, has a size that can be read and is not over what the site
     * decodes. Nothing is decoded.
     *
     * @param  bool  $anyType  also the size of a file of another type, for one that will be decoded all the same
     *
     * @throws UploadedImageRefusedException
     */
    public function assertWithinLimits(string $contents, bool $anyType = false): void
    {
        $mimeType = $this->typeOf($contents);

        if ($mimeType === null && ! $anyType) {
            return;
        }

        $pixels = $this->pixelsOf($contents);

        if ($pixels === 0 && $mimeType !== null) {
            throw UploadedImageRefusedException::unreadable();
        }

        $max = $mimeType === 'image/jpeg' ? $this->maxJpegPixels($contents) : UploadedImageRules::MAX_PIXELS;

        if ($pixels > $max) {
            throw UploadedImageRefusedException::tooManyPixels($max);
        }
    }

    /**
     * Whether the type is one of those with a picture this class reads: JPEG, PNG, WebP and GIF.
     */
    public function recognises(string $contents): bool
    {
        return $this->typeOf($contents) !== null;
    }

    /**
     * The image with its metadata cut out, without encoding it again; null when something but the picture
     * is left or it is not the size it was.
     */
    private function cut(string $contents, string $mimeType): ?string
    {
        try {
            $clean = $this->onlyPicture($this->metadata->clean($contents));
        } catch (Throwable) {
            return null;
        }

        return $clean !== null && $this->structure->sizeOfPicture($clean, $mimeType) === $this->declaredSize($contents) ? $clean : null;
    }

    /**
     * A JPEG is decoded reduced when it is optimized with a driver that can, and not at all when it is
     * upright and nothing is optimized.
     */
    private function maxJpegPixels(string $contents): int
    {
        $large = (bool) config('images.optimization.enabled', true)
            ? ReducedImageDecoder::reducesJpegWith($this->driver)
            : ! $this->metadata->mustDecode($contents);

        return $large ? UploadedImageRules::MAX_JPEG_PIXELS : UploadedImageRules::MAX_PIXELS;
    }

    /**
     * The pixels decoding an image would take, 0 when they cannot be read. A file can tell PHP one size and
     * the decoder another, hold a frame larger than the last or ask to be drawn on a larger canvas: the
     * largest counts, once for each frame unless it is an animation, which is never decoded.
     */
    private function pixelsOf(string $contents): int
    {
        $declared = $this->declaredSize($contents);
        $pixels = $declared === null ? 0 : $declared[0] * $declared[1];

        if (! extension_loaded('imagick') || $this->typeOf($contents) === null) {
            return $pixels;
        }

        try {
            $imagick = new Imagick;
            // Reads the headers only
            $imagick->pingImageBlob($contents);

            foreach ($imagick as $frame) {
                $canvas = $frame->getImagePage();
                $pixels = max($pixels, $frame->getImageWidth() * $frame->getImageHeight(), $canvas['width'] * $canvas['height']);
            }

            return $this->animation->isAnimated($contents) ? $pixels : $pixels * max(1, $imagick->getNumberImages());
        } catch (Throwable) {
            // A GIF is not read any other way; the rest go through ImageStructure or are decoded
            return $this->typeOf($contents) === 'image/gif' ? 0 : $pixels;
        }
    }

    /**
     * @return array{int, int}|null
     */
    private function declaredSize(string $contents): ?array
    {
        $size = @getimagesizefromstring($contents);

        return $size === false ? null : [$size[0], $size[1]];
    }

    private function typeOf(string $contents): ?string
    {
        return match (true) {
            // Two bytes and not the usual three: decoders skip anything between the first marker and the next
            str_starts_with($contents, "\xFF\xD8") => 'image/jpeg',
            str_starts_with($contents, "\x89PNG\r\n\x1A\n") => 'image/png',
            str_starts_with($contents, 'RIFF') && substr($contents, 8, 4) === 'WEBP' => 'image/webp',
            str_starts_with($contents, 'GIF87a'), str_starts_with($contents, 'GIF89a') => 'image/gif',
            default => null,
        };
    }
}
