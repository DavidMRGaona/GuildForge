<?php

declare(strict_types=1);

namespace App\Infrastructure\Media\Cloudinary;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Media\DTOs\MediaAssetDTO;
use App\Application\Media\Services\MediaFileIdResolverInterface;
use App\Application\Media\Services\MediaOriginalsInterface;
use App\Domain\Media\Exceptions\MediaCatalogUnavailableException;
use App\Domain\Media\ValueObjects\MediaFileId;
use Closure;
use Cloudinary\Cloudinary;
use DateTimeImmutable;
use DateTimeZone;
use finfo;
use Illuminate\Http\Client\Factory as HttpFactory;
use Throwable;

/**
 * Stored files of the site in Cloudinary (core#962). Originals are downloaded from the versioned
 * delivery URL the listing gave (the CDN, not the rate-limited Admin API; a URL without version
 * could be a copy the CDN still keeps), built without transformations only when the listing gave
 * none; a file is replaced by
 * uploading it again at the same public id with `overwrite` and `invalidate`, so its URLs keep
 * working and the CDN drops the copies it kept. The client is built on first use, like the catalog's.
 */
final class CloudinaryMediaOriginals implements MediaOriginalsInterface
{
    private const string RESOURCE_TYPE = 'image';

    private const int DOWNLOAD_TIMEOUT_SECONDS = 60;

    private ?Cloudinary $client = null;

    /**
     * @param  Closure(): Cloudinary  $cloudinary
     */
    public function __construct(
        private readonly Closure $cloudinary,
        private readonly MediaFileIdResolverInterface $resolver,
        private readonly ImpersonationContextInterface $impersonation,
        private readonly HttpFactory $http,
    ) {}

    public function storeName(): string
    {
        $name = $this->client()->configuration->cloud->cloudName;

        return is_string($name) && $name !== '' ? $name : '?';
    }

    public function read(MediaAssetDTO $asset): string
    {
        $publicId = $this->publicId($asset);

        try {
            $url = is_string($asset->deliveryUrl) && str_starts_with($asset->deliveryUrl, 'https://')
                ? $asset->deliveryUrl
                : (string) $this->client()->image($publicId)->toUrl();
            $response = $this->http->timeout(self::DOWNLOAD_TIMEOUT_SECONDS)->get($url);
        } catch (MediaCatalogUnavailableException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw MediaCatalogUnavailableException::because('download failed ('.$e::class.')', $e);
        }

        if (! $response->successful()) {
            $status = $response->status();

            // A missing or forbidden file stays so; timeouts, rate limits and server errors pass
            throw $response->clientError() && ! in_array($status, [408, 425, 429], true)
                ? MediaCatalogUnavailableException::refused('download answered '.$status)
                : MediaCatalogUnavailableException::because('download answered '.$status);
        }

        $contents = $response->body();

        if ($contents === '') {
            throw MediaCatalogUnavailableException::because('empty download');
        }

        return $contents;
    }

    public function overwrite(MediaAssetDTO $asset, string $contents): ?MediaAssetDTO
    {
        // Cloudinary is outside the rolled back transaction of an impersonation (core#572)
        if ($this->impersonation->isActive()) {
            throw MediaCatalogUnavailableException::refused('an impersonation is in progress');
        }

        $publicId = $this->publicId($asset);
        $mimeType = (new finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        $slash = strrpos($publicId, '/');

        try {
            $response = $this->client()->uploadApi()->upload(
                'data:'.(is_string($mimeType) ? $mimeType : 'application/octet-stream').';base64,'.base64_encode($contents),
                [
                    'public_id' => $publicId,
                    'resource_type' => self::RESOURCE_TYPE,
                    'type' => 'upload',
                    'overwrite' => true,
                    'invalidate' => true,
                    // The folder the images disk gives every upload
                    'asset_folder' => $slash === false ? '' : substr($publicId, 0, $slash),
                ],
            );
        } catch (MediaCatalogUnavailableException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw MediaCatalogUnavailableException::because('upload failed ('.$e::class.')', $e);
        }

        return $this->describe($response->getArrayCopy(), $asset->id);
    }

    /**
     * @param  array<array-key, mixed>  $answer
     */
    private function describe(array $answer, MediaFileId $expected): ?MediaAssetDTO
    {
        $publicId = $answer['public_id'] ?? null;
        $id = is_string($publicId) ? $this->resolver->fromPublicId($publicId) : null;
        $createdAt = $answer['created_at'] ?? null;
        $bytes = $answer['bytes'] ?? null;

        if (! $id instanceof MediaFileId || ! $id->equals($expected) || ! is_string($createdAt) || ! is_numeric($bytes)) {
            return null;
        }

        try {
            $uploadedAt = (new DateTimeImmutable($createdAt))->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }

        return new MediaAssetDTO(
            id: $id,
            resourceType: self::RESOURCE_TYPE,
            format: is_string($answer['format'] ?? null) ? $answer['format'] : null,
            bytes: (int) $bytes,
            width: is_numeric($answer['width'] ?? null) ? (int) $answer['width'] : null,
            height: is_numeric($answer['height'] ?? null) ? (int) $answer['height'] : null,
            uploadedAt: $uploadedAt,
            deliveryUrl: is_string($answer['secure_url'] ?? null) ? $answer['secure_url'] : null,
        );
    }

    /**
     * Without a prefix nothing is scoped to this site: a write could hit another site's file.
     */
    private function publicId(MediaAssetDTO $asset): string
    {
        $prefix = $this->resolver->prefix();

        if ($prefix === '') {
            throw MediaCatalogUnavailableException::refused('empty prefix: the store would not be scoped to the site');
        }

        if ($asset->resourceType !== self::RESOURCE_TYPE) {
            throw MediaCatalogUnavailableException::refused('only images are read and written');
        }

        return $prefix.'/'.$asset->id->value;
    }

    private function client(): Cloudinary
    {
        if ($this->client instanceof Cloudinary) {
            return $this->client;
        }

        try {
            return $this->client = ($this->cloudinary)();
        } catch (Throwable $e) {
            throw MediaCatalogUnavailableException::because('client could not be built ('.$e::class.')', $e);
        }
    }
}
