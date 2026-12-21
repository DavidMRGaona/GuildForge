<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One change of a retention period (core#1056). Entries are only ever added. The ids are UUIDv7,
 * so entries of one save keep their order by id. An amount is null while the period is switched off.
 *
 * @property string $id
 * @property string $period
 * @property int|null $previous_amount
 * @property int|null $new_amount
 * @property string|null $actor_id
 * @property Carbon $created_at
 */
final class PrivacyRetentionChangeModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    public const UPDATED_AT = null;

    protected $table = 'privacy_retention_changes';

    protected $fillable = [
        'period',
        'previous_amount',
        'new_amount',
        'actor_id',
    ];

    /**
     * Who made the change; trashed and anonymized accounts stay readable.
     *
     * @return BelongsTo<UserModel, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'actor_id')->withTrashed();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'previous_amount' => 'integer',
            'new_amount' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}
