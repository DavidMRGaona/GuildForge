<?php

declare(strict_types=1);

namespace App\Application\Media\Services;

use App\Application\Media\DTOs\MediaAssetDTO;
use App\Domain\Media\Exceptions\MediaCatalogUnavailableException;

/**
 * The stored bytes of the files the catalog lists, and the only way to replace them in place
 * (same public id, so every URL keeps working). Used by `media:strip-metadata` (core#962).
 */
interface MediaOriginalsInterface
{
    /**
     * The account that holds the files (the Cloudinary cloud name), to show before changing them.
     *
     * @throws MediaCatalogUnavailableException
     */
    public function storeName(): string;

    /**
     * The file as it was uploaded, without any transformation. Refusals that asking again will not
     * change (a missing file, an empty prefix) are MediaCatalogUnavailableException::refused().
     *
     * @throws MediaCatalogUnavailableException on any failure
     */
    public function read(MediaAssetDTO $asset): string;

    /**
     * Replaces the file with $contents at the same public id and drops the copies the CDN keeps.
     * Returns the file as the store now describes it, or null when its answer said nothing usable.
     *
     * @throws MediaCatalogUnavailableException on any failure, and while impersonating
     */
    public function overwrite(MediaAssetDTO $asset, string $contents): ?MediaAssetDTO;
}
