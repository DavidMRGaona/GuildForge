<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Private messages withdrawn from an account until a moment (core#906): it reads, it does not write.
 *
 * @property string $id
 * @property string $user_id
 * @property Carbon $until
 * @property string|null $by
 * @property string|null $reason
 * @property bool $for_person whether the reason was written for the person (core#1317); before, it was a note of the moderation
 * @property Carbon|null $told_at when its notice was about to leave
 * @property Carbon|null $ended_at given back before `until`
 * @property Carbon|null $created_at
 */
final class MessagingRestrictionModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    public const UPDATED_AT = null;

    protected $table = 'messaging_restrictions';

    protected $fillable = [
        'user_id',
        'until',
        'by',
        'reason',
        'for_person',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'until' => 'datetime',
            'for_person' => 'boolean',
            'told_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }
}
