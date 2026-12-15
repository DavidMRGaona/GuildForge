<?php

declare(strict_types=1);

namespace App\Infrastructure\Images\Metadata;

/**
 * One image format seen as a container of segments or chunks: what draws the picture, its
 * colour profile, and metadata (EXIF, IPTC, XMP, text) that can go without encoding it again.
 */
interface ImageMetadataContainer
{
    /** Whether the bytes are of this format (read from the signature, never from a name) */
    public function matches(string $contents): bool;

    /**
     * The same image without its metadata, keeping the colour profile and every segment or chunk
     * that changes how it is drawn. The very same string when there is nothing to remove.
     *
     * @throws UnreadableImageException
     */
    public function strip(string $contents): string;

    /**
     * The EXIF block (a TIFF structure), or null when there is none.
     *
     * @throws UnreadableImageException
     */
    public function exif(string $contents): ?string;

    /**
     * The ICC colour profile, or null when there is none or it cannot be read.
     *
     * @throws UnreadableImageException
     */
    public function iccProfile(string $contents): ?string;

    /**
     * Whether the picture is stored in an RGB colour space (so an RGB profile describes it), as
     * opposed to grey or CMYK.
     *
     * @throws UnreadableImageException
     */
    public function isRgb(string $contents): bool;

    /**
     * The image with this colour profile, unchanged when it already has one.
     *
     * @throws UnreadableImageException
     */
    public function withIccProfile(string $contents, string $profile): string;
}
