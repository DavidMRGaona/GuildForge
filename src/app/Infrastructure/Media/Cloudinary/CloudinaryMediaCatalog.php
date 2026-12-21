<?php

declare(strict_types=1);

namespace App\Infrastructure\Media\Cloudinary;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Media\DTOs\MediaAssetDTO;
use App\Application\Media\Services\MediaCatalogInterface;
use App\Application\Media\Services\MediaFileIdResolverInterface;
use App\Domain\Media\Enums\MediaDeliveryType;
use App\Domain\Media\Enums\MediaDestroyOutcome;
use App\Domain\Media\Exceptions\MediaCatalogUnavailableException;
use App\Domain\Media\ValueObjects\MediaFileId;
use Cloudinary\Api\Exception\NotFound;
use Cloudinary\Cloudinary;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Cloudinary admin/upload API behind the media library. Public files are listed as `image` resources only:
 * every upload goes through the disk as an image, and public raw ids keep their extension in Cloudinary
 * while stored paths normalize without it, so a used raw file could look unused. Private files (core#1015)
 * are listed as `raw` (the private store gives ids without extension) and `image`; Cloudinary keeps them
 * apart from public ones, so every call names the delivery type. A private file's address is never kept:
 * Cloudinary signs it for ever.
 */
final readonly class CloudinaryMediaCatalog implements MediaCatalogInterface
{
    /** What is listed, in order: delivery type and resource type */
    private const array LISTINGS = [['upload', 'image'], ['private', 'raw'], ['private', 'image']];

    private const int PAGE_SIZE = 500;

    public function __construct(
        private Cloudinary $cloudinary,
        private MediaFileIdResolverInterface $resolver,
        private ImpersonationContextInterface $impersonation,
    ) {}

    public function all(): array
    {
        $this->assertScoped();

        $assets = [];

        foreach (self::LISTINGS as [$deliveryType, $resourceType]) {
            array_push($assets, ...$this->listing(MediaDeliveryType::from($deliveryType), $resourceType));
        }

        return $assets;
    }

    /**
     * Every asset of one delivery and resource type, or an exception.
     *
     * @return list<MediaAssetDTO>
     */
    private function listing(MediaDeliveryType $deliveryType, string $resourceType): array
    {
        $assets = [];
        $cursor = null;
        /** @var array<string, true> $seenCursors */
        $seenCursors = [];

        try {
            do {
                $options = [
                    'type' => $deliveryType->value,
                    'resource_type' => $resourceType,
                    'prefix' => $this->resolver->prefix().'/',
                    'max_results' => self::PAGE_SIZE,
                ];

                if ($cursor !== null) {
                    $options['next_cursor'] = $cursor;
                }

                $response = $this->cloudinary->adminApi()->assets($options);
                $resources = $response['resources'] ?? null;

                if (! is_array($resources)) {
                    throw MediaCatalogUnavailableException::because('malformed listing');
                }

                foreach ($resources as $resource) {
                    $asset = is_array($resource) ? $this->toDto($resource, $resourceType, $deliveryType) : null;

                    if ($asset instanceof MediaAssetDTO) {
                        $assets[] = $asset;
                    }
                }

                $next = $response['next_cursor'] ?? null;
                $cursor = is_string($next) && $next !== '' ? $next : null;

                // A cursor handed out twice would page forever: the listing is not trusted
                if ($cursor !== null) {
                    if (isset($seenCursors[$cursor])) {
                        throw MediaCatalogUnavailableException::because('repeated listing cursor');
                    }

                    $seenCursors[$cursor] = true;
                }
            } while ($cursor !== null);
        } catch (MediaCatalogUnavailableException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw MediaCatalogUnavailableException::because('listing failed ('.$e::class.')', $e);
        }

        return $assets;
    }

    public function find(MediaFileId $id, string $resourceType, MediaDeliveryType $deliveryType = MediaDeliveryType::Upload): ?MediaAssetDTO
    {
        $this->assertScoped();

        try {
            $response = $this->cloudinary->adminApi()->asset($this->publicId($id), [
                'resource_type' => $resourceType,
                'type' => $deliveryType->value,
            ]);

            return $this->toDto($response->getArrayCopy(), $resourceType, $deliveryType);
        } catch (NotFound) {
            return null;
        } catch (MediaCatalogUnavailableException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw MediaCatalogUnavailableException::because('lookup failed ('.$e::class.')', $e);
        }
    }

    public function destroy(MediaFileId $id, string $resourceType, MediaDeliveryType $deliveryType = MediaDeliveryType::Upload): MediaDestroyOutcome
    {
        $this->assertScoped();

        // Cloudinary is outside the rolled back transaction of an impersonation (core#572)
        if ($this->impersonation->isActive()) {
            throw MediaCatalogUnavailableException::because('an impersonation is in progress');
        }

        try {
            $response = $this->cloudinary->uploadApi()->destroy($this->publicId($id), [
                'resource_type' => $resourceType,
                'type' => $deliveryType->value,
                'invalidate' => true,
            ]);
            $result = $response['result'] ?? null;
        } catch (NotFound) {
            return MediaDestroyOutcome::Missing;
        } catch (Throwable $e) {
            throw MediaCatalogUnavailableException::because('delete failed ('.$e::class.')', $e);
        }

        return match ($result) {
            'ok' => MediaDestroyOutcome::Deleted,
            'not found' => MediaDestroyOutcome::Missing,
            default => throw MediaCatalogUnavailableException::because(
                'unexpected delete result '.(is_string($result) ? "'{$result}'" : 'of another type'),
            ),
        };
    }

    private function publicId(MediaFileId $id): string
    {
        return $this->resolver->prefix().'/'.$id->value;
    }

    /**
     * Without a prefix nothing is scoped to this site: an unscoped listing would look empty
     * (and make a sync drop every row) and an unscoped delete could hit another site's files.
     */
    private function assertScoped(): void
    {
        if ($this->resolver->prefix() === '') {
            throw MediaCatalogUnavailableException::because('empty prefix: the catalog would not be scoped to the site');
        }
    }

    /**
     * @param  array<array-key, mixed>  $resource
     */
    private function toDto(array $resource, string $resourceType, MediaDeliveryType $deliveryType): ?MediaAssetDTO
    {
        $publicId = $resource['public_id'] ?? null;
        $id = is_string($publicId) ? $this->resolver->fromPublicId($publicId) : null;

        if (! $id instanceof MediaFileId) {
            return null;
        }

        $createdAt = $resource['created_at'] ?? null;

        if (! is_string($createdAt)) {
            throw MediaCatalogUnavailableException::because('asset without a creation date');
        }

        try {
            $uploadedAt = (new DateTimeImmutable($createdAt))->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable $e) {
            throw MediaCatalogUnavailableException::because('asset with an unreadable creation date', $e);
        }

        return new MediaAssetDTO(
            id: $id,
            resourceType: $resourceType,
            format: is_string($resource['format'] ?? null) ? $resource['format'] : null,
            bytes: is_numeric($resource['bytes'] ?? null) ? (int) $resource['bytes'] : 0,
            width: is_numeric($resource['width'] ?? null) ? (int) $resource['width'] : null,
            height: is_numeric($resource['height'] ?? null) ? (int) $resource['height'] : null,
            uploadedAt: $uploadedAt,
            // A private file's address carries a signature that never expires
            deliveryUrl: $deliveryType->isPublic() && is_string($resource['secure_url'] ?? null) ? $resource['secure_url'] : null,
            deliveryType: $deliveryType,
        );
    }
}
