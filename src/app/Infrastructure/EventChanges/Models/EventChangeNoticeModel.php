<?php

declare(strict_types=1);

namespace App\Infrastructure\EventChanges\Models;

use App\Domain\EventChanges\EventSchedule;
use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What whoever goes to an event last heard of its date, time and place, and when the notice waiting
 * to go out is due (core#1027). One row per event, gone with it.
 *
 * @property string $event_id
 * @property Carbon $notified_start_date
 * @property Carbon $notified_end_date
 * @property string|null $notified_location
 * @property Carbon|null $due_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class EventChangeNoticeModel extends Model
{
    use StoresInstantsInStorageTimezone;

    public $incrementing = false;

    protected $table = 'event_change_notices';

    protected $primaryKey = 'event_id';

    protected $keyType = 'string';

    protected $fillable = [
        'event_id',
        'notified_start_date',
        'notified_end_date',
        'notified_location',
        'due_at',
    ];

    public function notified(): EventSchedule
    {
        return new EventSchedule(
            DateTimeImmutable::createFromInterface($this->notified_start_date),
            DateTimeImmutable::createFromInterface($this->notified_end_date),
            $this->notified_location,
        );
    }

    public function notify(EventSchedule $schedule): void
    {
        $this->notified_start_date = Carbon::instance($schedule->start);
        $this->notified_end_date = Carbon::instance($schedule->end);
        $this->notified_location = $schedule->location;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'notified_start_date' => 'datetime',
            'notified_end_date' => 'datetime',
            'due_at' => 'datetime',
        ];
    }
}
