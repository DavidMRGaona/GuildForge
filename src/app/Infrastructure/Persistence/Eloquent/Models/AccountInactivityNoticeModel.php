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
 * @property Carbon|null $created_at when it was written down, before sending it; null in one from before core#1270
 * @property Carbon|null $sent_at null while it is being sent, and for ever when that was cut short
 * @property Carbon $leaves_at the day the mail names
 * @property string|null $mail_id row of the mail log with the mail that left
 * @property Carbon|null $arrived_at when it was taken as arrived: some days passed without a bounce
 * @property Carbon|null $undelivered_at when it was found out that the mail did not arrive, or that nothing shows it did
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
        'created_at',
        'sent_at',
        'leaves_at',
        'mail_id',
        'arrived_at',
        'undelivered_at',
    ];

    /** Null while it has not left: nobody was warned */
    public function told(): ?InactivityNotice
    {
        return $this->sent_at === null ? null : new InactivityNotice(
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
            'created_at' => 'datetime',
            'sent_at' => 'datetime',
            'leaves_at' => 'datetime',
            'arrived_at' => 'datetime',
            'undelivered_at' => 'datetime',
        ];
    }
}
