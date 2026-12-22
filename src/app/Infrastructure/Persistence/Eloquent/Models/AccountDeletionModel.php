<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Models;

use App\Domain\AccountDeletion\Enums\AccountDeletionReason;
use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An account waiting to be anonymized (core#1057); written only through AccountDeletionInterface.
 *
 * @property string $id
 * @property string $user_id
 * @property AccountDeletionReason $reason
 * @property Carbon $requested_at
 * @property Carbon $due_at
 * @property Carbon|null $modules_reminded_at when the administration was reminded of the modules that would keep their data
 */
final class AccountDeletionModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    public $timestamps = false;

    protected $table = 'account_deletions';

    protected $fillable = [
        'user_id',
        'reason',
        'requested_at',
        'due_at',
        'modules_reminded_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reason' => AccountDeletionReason::class,
            'requested_at' => 'datetime',
            'due_at' => 'datetime',
            'modules_reminded_at' => 'datetime',
        ];
    }
}
