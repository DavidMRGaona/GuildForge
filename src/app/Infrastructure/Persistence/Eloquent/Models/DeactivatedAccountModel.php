<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Models;

use App\Domain\AccountDeletion\ValueObjects\InactivityNotice;
use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An account the administration deactivated that was kept, or that it was told is about to be anonymized
 * (core#1265); written only by DeactivatedAccounts.
 *
 * @property string $user_id
 * @property Carbon|null $kept_at when somebody last chose to keep it: its period starts again
 * @property Carbon|null $notice_sent_at
 * @property Carbon|null $erases_at the day it may be anonymized from, as told
 * @property Carbon|null $notice_undelivered_at when it was found out that the notice reached nobody
 */
final class DeactivatedAccountModel extends Model
{
    use StoresInstantsInStorageTimezone;

    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'deactivated_accounts';

    protected $primaryKey = 'user_id';

    protected $keyType = 'string';

    protected $fillable = [
        'user_id',
        'kept_at',
        'notice_sent_at',
        'erases_at',
        'notice_undelivered_at',
    ];

    public function notice(): ?InactivityNotice
    {
        return $this->notice_sent_at instanceof Carbon && $this->erases_at instanceof Carbon
            ? new InactivityNotice($this->notice_sent_at->toImmutable(), $this->erases_at->toImmutable(), $this->notice_undelivered_at !== null)
            : null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kept_at' => 'datetime',
            'notice_sent_at' => 'datetime',
            'erases_at' => 'datetime',
            'notice_undelivered_at' => 'datetime',
        ];
    }
}
