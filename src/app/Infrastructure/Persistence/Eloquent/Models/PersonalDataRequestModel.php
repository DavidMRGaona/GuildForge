<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Models;

use App\Domain\PersonalData\Requests\PersonalDataRequestAction;
use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One thing the administration did with somebody's personal data (core#1059). Written only by
 * PersonalDataRequestLog and never changed. The address is never here, only its fingerprint (AddressMark).
 *
 * @property string $id
 * @property PersonalDataRequestAction $action
 * @property string|null $actor_id
 * @property string|null $user_id
 * @property string|null $address_mark
 * @property list<array{source: string, until: string|null, at_least?: bool, review: bool, rest_erased?: bool}> $kept `at_least` since core#1165, `rest_erased` since core#1381
 * @property array{inactive: list<string>, uninstalled: list<string>, undeclared: list<string>} $modules_left_out
 * @property int $files_left_out since core#1155
 * @property Carbon $created_at
 */
final class PersonalDataRequestModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    public const UPDATED_AT = null;

    protected $table = 'personal_data_requests';

    protected $fillable = [
        'action',
        'actor_id',
        'user_id',
        'address_mark',
        'kept',
        'modules_left_out',
        'files_left_out',
    ];

    /**
     * Who did it; deactivated and anonymized accounts stay readable.
     *
     * @return BelongsTo<UserModel, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'actor_id')->withTrashed();
    }

    /**
     * Whose data it was, when it was an account's.
     *
     * @return BelongsTo<UserModel, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'user_id')->withTrashed();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'action' => PersonalDataRequestAction::class,
            'kept' => 'array',
            'modules_left_out' => 'array',
            'files_left_out' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}
