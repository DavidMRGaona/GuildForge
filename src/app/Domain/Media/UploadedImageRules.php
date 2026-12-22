<?php

declare(strict_types=1);

namespace App\Domain\Media;

/**
 * Limits of the images uploaded to the site (core#1096). Decoding one takes memory in proportion to its
 * pixels, whatever the file weighs, and Imagick takes it outside PHP's memory_limit.
 */
final class UploadedImageRules
{
    /** Largest image decoded whole: some 390 MB for a PNG of 24 megapixels, twice as much for a turned photo */
    public const int MAX_PIXELS = 25_000_000;

    /**
     * Largest JPEG, which is decoded near the size it is stored with (some 210 MB for a photo of 48
     * megapixels). A phone of 64 megapixels takes photos a little over them (9248 × 6936)
     */
    public const int MAX_JPEG_PIXELS = 64_500_000;
}
