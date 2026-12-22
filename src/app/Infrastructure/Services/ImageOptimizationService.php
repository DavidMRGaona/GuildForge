<?php

declare(strict_types=1);

namespace App\Infrastructure\Services;

use App\Application\DTOs\ImageOptimizationSettingsDTO;
use App\Application\Services\ImageOptimizationServiceInterface;
use App\Domain\Media\Exceptions\UploadedImageRefusedException;
use App\Infrastructure\Images\AnimatedImageDetector;
use App\Infrastructure\Images\ImageMetadataStripper;
use App\Infrastructure\Images\ReducedImageDecoder;
use App\Infrastructure\Images\UploadedImageCleaner;
use finfo;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\Encoders\AutoEncoder;
use Intervention\Image\Encoders\GifEncoder;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Encoders\PngEncoder;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\Interfaces\DriverInterface;
use Intervention\Image\Interfaces\EncoderInterface;
use Intervention\Image\Interfaces\ImageInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Service for optimizing images before upload using Intervention Image.
 *
 * Features:
 * - Resizes images that exceed maximum dimensions (preserves aspect ratio)
 * - Compresses images with configurable quality
 * - Optional format conversion
 * - Skips animated images (GIF, APNG, animated WebP; detected from their bytes, whatever
 *   MIME type is claimed) and returns their original bytes, so no frame is lost
 * - Removes EXIF (GPS included), IPTC and XMP from every JPEG, PNG and WebP, also when the
 *   optimization is off or skipped, keeping the colour profile and setting the picture upright
 *   first (core#962, ImageMetadataStripper)
 * - An image that cannot be optimized is stored without its metadata; one that cannot be read, whose
 *   metadata cannot be removed for sure or with too many pixels is refused, never stored as uploaded
 *   (core#1096, UploadedImageCleaner)
 * - Decodes a large JPEG already reduced (ReducedImageDecoder), so its pixels do not decide the memory
 * - Prefers Imagick driver, falls back to GD
 */
final readonly class ImageOptimizationService implements ImageOptimizationServiceInterface
{
    private const array OPTIMIZABLE_MIME_TYPES = [
        'image/jpeg',
        'image/jpg',
        'image/png',
        'image/webp',
        'image/gif',
    ];

    private ReducedImageDecoder $decoder;

    private ImageMetadataStripper $metadata;

    private UploadedImageCleaner $cleaner;

    public function __construct(
        private LoggerInterface $logger,
        ?DriverInterface $driver = null,
        private AnimatedImageDetector $animation = new AnimatedImageDetector,
        ?ImageMetadataStripper $metadata = null,
    ) {
        $driver ??= $this->defaultDriver();
        $this->decoder = new ReducedImageDecoder($driver);
        $this->metadata = $metadata ?? new ImageMetadataStripper($driver, $animation);
        $this->cleaner = new UploadedImageCleaner($driver, $this->metadata, $animation);
    }

    public function optimize(string $contents, ?string $mimeType = null, ?ImageOptimizationSettingsDTO $settings = null): string
    {
        $settings ??= ImageOptimizationSettingsDTO::fromConfig();

        // Auto-detect MIME type if not provided
        $mimeType ??= $this->detectMimeType($contents);

        try {
            return $this->stored($contents, $mimeType, $settings);
        } catch (UploadedImageRefusedException $e) {
            // Only the type, the size and classes: never its contents or a position
            $this->logger->warning('An uploaded image was refused', [
                'reason' => $e->reason->value,
                'exception' => $e->cause,
                'mime_type' => $mimeType,
                'size' => strlen($contents),
            ]);

            throw $e;
        }
    }

    public function isEnabled(): bool
    {
        return (bool) config('images.optimization.enabled', true);
    }

    public function isOptimizableMimeType(?string $mimeType): bool
    {
        if ($mimeType === null) {
            return false;
        }

        return in_array(strtolower($mimeType), self::OPTIMIZABLE_MIME_TYPES, true);
    }

    private function shouldOptimize(string $contents, string $mimeType, ImageOptimizationSettingsDTO $settings): bool
    {
        return $this->isEnabled()
            && $this->isOptimizableMimeType($mimeType)
            && strlen($contents) >= $settings->minSizeBytes
            // Animated images keep their frames (the setting keeps its historical GIF-only name)
            && (! $settings->skipAnimatedGif || ! $this->animation->isAnimated($contents));
    }

    /**
     * The image optimized, or only without its metadata when it is not optimized or that fails.
     *
     * @throws UploadedImageRefusedException
     */
    private function stored(string $contents, ?string $mimeType, ImageOptimizationSettingsDTO $settings): string
    {
        $optimize = $mimeType !== null && $this->shouldOptimize($contents, $mimeType, $settings);
        $this->cleaner->assertWithinLimits($contents, anyType: $optimize);

        if ($optimize) {
            try {
                $optimized = $this->cleaner->onlyPicture($this->metadata->cleanEncoded($this->processImage($contents, $mimeType, $settings), $contents));

                if ($optimized !== null) {
                    return $optimized;
                }
            } catch (UploadedImageRefusedException $e) {
                throw $e;
            } catch (Throwable $e) {
                // The message only: the exception's arguments are never logged
                $this->logger->warning('Image optimization failed, storing the image without optimizing it', [
                    'error' => $e->getMessage(),
                    'mime_type' => $mimeType,
                    'size' => strlen($contents),
                ]);
            }
        }

        return $this->cleaner->clean($contents);
    }

    /**
     * The decoded image. One of a type the site cleans that cannot be decoded holds no picture.
     */
    private function decoded(string $contents, ImageOptimizationSettingsDTO $settings): ImageInterface
    {
        try {
            return $this->decoder->decode($contents, max($settings->maxWidth, $settings->maxHeight));
        } catch (Throwable $e) {
            throw $this->cleaner->recognises($contents) ? UploadedImageRefusedException::unreadable($e::class) : $e;
        }
    }

    /**
     * Process and optimize the image.
     */
    private function processImage(string $contents, string $mimeType, ImageOptimizationSettingsDTO $settings): string
    {
        $image = $this->metadata->upright($this->decoded($contents, $settings), $contents);

        // Get original dimensions
        $originalWidth = $image->width();
        $originalHeight = $image->height();

        // Only resize if exceeds limits (scaleDown preserves aspect ratio)
        if ($originalWidth > $settings->maxWidth || $originalHeight > $settings->maxHeight) {
            $image = $image->scaleDown($settings->maxWidth, $settings->maxHeight);
        }

        // Encode with appropriate encoder
        $encoder = $this->getEncoder($mimeType, $settings);
        $encoded = $image->encode($encoder);

        return (string) $encoded;
    }

    /**
     * Get the appropriate encoder based on settings and MIME type.
     */
    private function getEncoder(string $mimeType, ImageOptimizationSettingsDTO $settings): EncoderInterface
    {
        // If format conversion is requested, use that format
        $targetFormat = $settings->format ?? $this->mimeTypeToFormat($mimeType);

        return match ($targetFormat) {
            'jpg', 'jpeg' => new JpegEncoder($settings->quality),
            'png' => new PngEncoder,
            'webp' => new WebpEncoder($settings->quality),
            'gif' => new GifEncoder,
            // AutoEncoder auto-detects format from image, quality is set via separate encoders
            default => new AutoEncoder,
        };
    }

    /**
     * Convert MIME type to format string.
     */
    private function mimeTypeToFormat(string $mimeType): string
    {
        return match (strtolower($mimeType)) {
            'image/jpeg', 'image/jpg' => 'jpeg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            default => 'jpeg',
        };
    }

    /**
     * Detect MIME type from file contents.
     */
    private function detectMimeType(string $contents): ?string
    {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->buffer($contents);

        return $mimeType !== false ? $mimeType : null;
    }

    /**
     * Prefer Imagick for better quality and performance, fall back to GD.
     */
    private function defaultDriver(): DriverInterface
    {
        return extension_loaded('imagick') ? new ImagickDriver : new GdDriver;
    }
}
