<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A notice to the administration about deactivated accounts about to be anonymized (core#1265); written only
 * by DeactivatedAccounts.
 *
 * @property string $id
 * @property Carbon $created_at
 * @property Carbon|null $sent_at null while it is being sent, and for ever when that was cut short
 * @property list<string>|null $mails rows of the mail log with the ones that left
 * @property Carbon|null $arrived_at when it was known for good to have reached somebody
 * @property Carbon|null $undelivered_at when it was found out that it reached nobody
 */
final class DeactivatedAccountNoticeModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    public const null UPDATED_AT = null;

    protected $table = 'deactivated_account_notices';

    protected $fillable = [
        'sent_at',
        'mails',
        'arrived_at',
        'undelivered_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'mails' => 'array',
            'arrived_at' => 'datetime',
            'undelivered_at' => 'datetime',
        ];
    }
}
