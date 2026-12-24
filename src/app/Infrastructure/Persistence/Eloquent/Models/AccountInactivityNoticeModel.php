<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Models;

use App\Domain\AccountDeletion\ValueObjects\InactivityNotice;
use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An account warned that nobody uses it (core#1060); written only by InactiveAccounts.
 *
 * @property string $user_id
 * @property Carbon $sent_at
 * @property Carbon $leaves_at the day the mail names
 * @property Carbon|null $undelivered_at when it was found out that the mail did not arrive
 */
final class AccountInactivityNoticeModel extends Model
{
    use StoresInstantsInStorageTimezone;

    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'account_inactivity_notices';

    protected $primaryKey = 'user_id';

    protected $keyType = 'string';

    protected $fillable = [
        'user_id',
        'sent_at',
        'leaves_at',
        'undelivered_at',
    ];

    public function describe(): InactivityNotice
    {
        return new InactivityNotice(
            $this->sent_at->toImmutable(),
            $this->leaves_at->toImmutable(),
            $this->undelivered_at !== null,
        );
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'leaves_at' => 'datetime',
            'undelivered_at' => 'datetime',
        ];
    }
}
