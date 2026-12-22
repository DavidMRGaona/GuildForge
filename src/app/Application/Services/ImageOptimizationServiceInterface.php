<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\DTOs\ImageOptimizationSettingsDTO;
use App\Domain\Media\Exceptions\UploadedImageRefusedException;

/**
 * Service for optimizing images before upload to external storage.
 *
 * Handles resizing, compression, format conversion and the removal of metadata. An image that cannot
 * be optimized is only cleaned; one that cannot be cleaned is refused, never handed back (core#1096).
 */
interface ImageOptimizationServiceInterface
{
    /**
     * Optimize an image.
     *
     * Returns the optimized image, or the image without its metadata if optimization is disabled,
     * not applicable, or fails. Other files (SVG, ICO…) are returned as they are.
     *
     * @param  string  $contents  The raw image file contents
     * @param  string|null  $mimeType  The MIME type (auto-detected if null)
     * @param  ImageOptimizationSettingsDTO|null  $settings  Custom settings (uses config defaults if null)
     * @return string The image to store
     *
     * @throws UploadedImageRefusedException when it cannot be read or cleaned, or has too many pixels
     */
    public function optimize(string $contents, ?string $mimeType = null, ?ImageOptimizationSettingsDTO $settings = null): string;

    /**
     * Check if optimization is enabled globally.
     */
    public function isEnabled(): bool;

    /**
     * Check if a MIME type is eligible for optimization.
     *
     * @param  string|null  $mimeType  The MIME type to check
     * @return bool True if the MIME type can be optimized
     */
    public function isOptimizableMimeType(?string $mimeType): bool;
}
