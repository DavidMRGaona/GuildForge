<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Why the administration deactivated an account (core#1317), written for its owner to read. Only when they are
 * told, and only while the account is deactivated: ForgetStaleAccountDeletion takes it away when it comes back.
 *
 * @property string $id
 * @property string $user_id
 * @property string $reason
 * @property Carbon $created_at
 */
final class AccountDeactivationReasonModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    public const UPDATED_AT = null;

    protected $table = 'account_deactivation_reasons';

    protected $fillable = [
        'user_id',
        'reason',
    ];
}
