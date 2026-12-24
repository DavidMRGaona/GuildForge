<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Models;

use App\Domain\AccountDeletion\ValueObjects\InactivityNotice;
use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An account the administration deactivated that was kept, or that it was told is about to be anonymized
 * (core#1265); written only by DeactivatedAccounts.
 *
 * @property string $user_id
 * @property Carbon|null $kept_at when somebody last chose to keep it: its period starts again
 * @property string|null $notice_id
 * @property Carbon|null $erases_at the day it may be anonymized from, as told
 * @property-read DeactivatedAccountNoticeModel|null $notice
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
        'notice_id',
        'erases_at',
    ];

    /**
     * @return BelongsTo<DeactivatedAccountNoticeModel, $this>
     */
    public function notice(): BelongsTo
    {
        return $this->belongsTo(DeactivatedAccountNoticeModel::class, 'notice_id');
    }

    /** What the administration was told of it; null while it was not, or the notice is still being sent */
    public function told(): ?InactivityNotice
    {
        $notice = $this->notice;

        return $notice instanceof DeactivatedAccountNoticeModel && $notice->sent_at instanceof Carbon && $this->erases_at instanceof Carbon
            ? new InactivityNotice($notice->sent_at->toImmutable(), $this->erases_at->toImmutable(), $notice->undelivered_at !== null)
            : null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kept_at' => 'datetime',
            'erases_at' => 'datetime',
        ];
    }
}
