<?php

declare(strict_types=1);

namespace App\Infrastructure\EventChanges;

use App\Application\EventChanges\Services\EventScheduleNoticesInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\EventChanges\EventChangeNoticeRules;
use App\Domain\EventChanges\EventSchedule;
use App\Infrastructure\EventChanges\Jobs\NotifyEventScheduleChangeJob;
use App\Infrastructure\EventChanges\Models\EventChangeNoticeModel;
use Closure;
use DateTimeInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Bound scoped: the quiet saves of this request or job are kept here, never beyond it.
 */
final class EventScheduleNotices implements EventScheduleNoticesInterface
{
    /** @var array<string, int> events whose saves are quiet now, by how many quietly() calls are running */
    private array $quiet = [];

    public function __construct(
        private readonly ImpersonationContextInterface $impersonation,
        private readonly TimezoneServiceInterface $timezone,
    ) {}

    public function quietly(string $eventId, Closure $save): mixed
    {
        $key = strtolower($eventId);
        $this->quiet[$key] = ($this->quiet[$key] ?? 0) + 1;

        try {
            return $save();
        } finally {
            if (--$this->quiet[$key] === 0) {
                unset($this->quiet[$key]);
            }
        }
    }

    public function recordChange(string $eventId, EventSchedule $before, EventSchedule $after): void
    {
        // The safety net undoes the save anyway; nothing of it may reach the queue
        if ($this->impersonation->isActive()) {
            return;
        }

        if (isset($this->quiet[strtolower($eventId)])) {
            $this->takeAsHeard($eventId, $after);

            return;
        }

        // Nobody is told about an event that is over
        if ($after->end->getTimestamp() <= now()->getTimestamp()) {
            return;
        }

        $notice = $this->lockedNotice($eventId, $before);
        // Every edit starts the wait again; the job of an earlier edit sees it is no longer due
        $dueAt = now()->addMinutes(EventChangeNoticeRules::WAIT_MINUTES)->startOfSecond();
        $notice->due_at = $dueAt;
        $notice->save();

        NotifyEventScheduleChangeJob::dispatch($eventId, $dueAt->toIso8601String())
            ->delay($dueAt)
            ->afterCommit();
    }

    private function takeAsHeard(string $eventId, EventSchedule $after): void
    {
        $notice = $this->lockedNotice($eventId, $after);
        // A notice already waiting goes out with the event as it is then, this change included
        if ($notice->due_at === null) {
            $notice->notify($after);
            $notice->save();
        }

        Log::info('Event saved without notifying whoever goes', [
            'actor_id' => Auth::id(),
            'event_id' => $eventId,
        ]);
    }

    /**
     * The event's row, created with $initial as what was last heard of when it has none yet, and
     * locked: two saves of the same event never both create it or both queue from a stale row.
     */
    private function lockedNotice(string $eventId, EventSchedule $initial): EventChangeNoticeModel
    {
        $now = $this->storage(now());
        EventChangeNoticeModel::query()->insertOrIgnore([
            'event_id' => $eventId,
            'notified_start_date' => $this->storage($initial->start),
            'notified_end_date' => $this->storage($initial->end),
            'notified_location' => $initial->location,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return EventChangeNoticeModel::query()->lockForUpdate()->findOrFail($eventId);
    }

    /** Query bindings bypass the model's storage zone */
    private function storage(DateTimeInterface $instant): string
    {
        return $this->timezone->toStorage($instant)->format('Y-m-d H:i:s');
    }
}
