<?php

declare(strict_types=1);

namespace App\Application\Media\DTOs;

use App\Domain\Media\Enums\MediaDeliveryType;
use App\Domain\Media\ValueObjects\MediaFileId;
use DateTimeImmutable;

final readonly class MediaAssetDTO
{
    public function __construct(
        public MediaFileId $id,
        public string $resourceType,
        public ?string $format,
        public int $bytes,
        public ?int $width,
        public ?int $height,
        public DateTimeImmutable $uploadedAt,
        /** Delivery URL of the stored original with its version, when the store gave it; never for a private file */
        public ?string $deliveryUrl = null,
        /** How the store delivers the file (core#1015) */
        public MediaDeliveryType $deliveryType = MediaDeliveryType::Upload,
    ) {}
}
