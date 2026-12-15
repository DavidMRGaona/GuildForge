<?php

declare(strict_types=1);

namespace App\Infrastructure\Services;

use App\Application\DTOs\ImageOptimizationSettingsDTO;
use App\Application\Services\ImageOptimizationServiceInterface;
use App\Infrastructure\Images\AnimatedImageDetector;
use App\Infrastructure\Images\ImageMetadataStripper;
use finfo;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\Encoders\AutoEncoder;
use Intervention\Image\Encoders\GifEncoder;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Encoders\PngEncoder;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\DriverInterface;
use Intervention\Image\Interfaces\EncoderInterface;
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
 * - Graceful fallback on any error: an image that cannot be optimized is stored without its
 *   metadata, and one whose metadata cannot be removed is stored as uploaded, with a warning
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

    private ImageManager $imageManager;

    private ImageMetadataStripper $metadata;

    public function __construct(
        private LoggerInterface $logger,
        ?DriverInterface $driver = null,
        private AnimatedImageDetector $animation = new AnimatedImageDetector,
        ?ImageMetadataStripper $metadata = null,
    ) {
        $driver ??= $this->defaultDriver();
        // The EXIF orientation is applied by the metadata stripper, the same way with every driver
        $this->imageManager = new ImageManager($driver, autoOrientation: false);
        $this->metadata = $metadata ?? new ImageMetadataStripper($driver, $animation);
    }

    public function optimize(string $contents, ?string $mimeType = null, ?ImageOptimizationSettingsDTO $settings = null): string
    {
        $settings ??= ImageOptimizationSettingsDTO::fromConfig();

        // Auto-detect MIME type if not provided
        $mimeType ??= $this->detectMimeType($contents);

        if ($mimeType !== null && $this->shouldOptimize($contents, $mimeType, $settings)) {
            try {
                return $this->metadata->cleanEncoded($this->processImage($contents, $mimeType, $settings), $contents);
            } catch (Throwable $e) {
                // The message only: the exception's arguments are never logged
                $this->logger->warning('Image optimization failed, storing the image without optimizing it', [
                    'error' => $e->getMessage(),
                    'mime_type' => $mimeType,
                    'size' => strlen($contents),
                ]);
            }
        }

        return $this->withoutMetadata($contents, $mimeType);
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
     * The image without EXIF, IPTC and XMP, or as uploaded when they cannot be removed. Only the
     * type, the size and the exception class are logged: never its contents or a position.
     */
    private function withoutMetadata(string $contents, ?string $mimeType): string
    {
        try {
            return $this->metadata->clean($contents);
        } catch (Throwable $e) {
            $this->logger->warning('Image metadata could not be removed, storing the image as uploaded', [
                'exception' => $e::class,
                'mime_type' => $mimeType,
                'size' => strlen($contents),
            ]);

            return $contents;
        }
    }

    /**
     * Process and optimize the image.
     */
    private function processImage(string $contents, string $mimeType, ImageOptimizationSettingsDTO $settings): string
    {
        $image = $this->metadata->upright($this->imageManager->decodeBinary($contents), $contents);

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
