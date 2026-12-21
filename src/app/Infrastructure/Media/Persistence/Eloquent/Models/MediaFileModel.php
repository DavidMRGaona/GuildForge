<?php

declare(strict_types=1);

namespace App\Infrastructure\Media\Persistence\Eloquent\Models;

use App\Domain\Media\Enums\MediaDeliveryType;
use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $file_id
 * @property string $resource_type
 * @property MediaDeliveryType $delivery_type how Cloudinary delivers the file (core#1015)
 * @property string $folder
 * @property string|null $format
 * @property int $bytes
 * @property int|null $width
 * @property int|null $height
 * @property Carbon $uploaded_at
 * @property Carbon $last_seen_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class MediaFileModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'media_files';

    protected $fillable = [
        'id',
        'file_id',
        'resource_type',
        'delivery_type',
        'folder',
        'format',
        'bytes',
        'width',
        'height',
        'uploaded_at',
        'last_seen_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'delivery_type' => MediaDeliveryType::class,
            'bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'uploaded_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    /**
     * A file of the private store (core#1015): never drawn, opened or named by its address. A row built in
     * memory without a delivery type is a public one, as every file stored before.
     */
    public function isPrivate(): bool
    {
        $deliveryType = $this->getAttribute('delivery_type');

        return $deliveryType instanceof MediaDeliveryType && ! $deliveryType->isPublic();
    }

    /**
     * @return HasMany<MediaUsageModel, $this>
     */
    public function usages(): HasMany
    {
        return $this->hasMany(MediaUsageModel::class, 'file_id', 'file_id');
    }
}
