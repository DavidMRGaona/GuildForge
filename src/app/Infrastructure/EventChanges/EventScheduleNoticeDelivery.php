<?php

declare(strict_types=1);

namespace App\Infrastructure\EventChanges;

use App\Application\EventParticipants\Services\EventParticipantsInterface;
use App\Domain\EventChanges\EventSchedule;
use App\Infrastructure\EventChanges\Models\EventChangeNoticeModel;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\EventScheduleChangedNotification;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Sends a notice whose wait is over (core#1027): compares the event as it is now with what whoever
 * goes last heard of and, when something differs, tells everybody who takes part in it, as the
 * event's participant sources say (core#1004).
 */
final readonly class EventScheduleNoticeDelivery
{
    /** Accounts per query and per batch of notices */
    private const int CHUNK = 500;

    public function __construct(
        private EventParticipantsInterface $participants,
    ) {}

    public function deliver(string $eventId, string $dueAt): void
    {
        $claimed = DB::transaction(fn (): ?array => $this->claim($eventId, $dueAt));
        if ($claimed === null) {
            return;
        }

        [$before, $after, $userIds] = $claimed;
        foreach (array_chunk($userIds, self::CHUNK) as $chunk) {
            Notification::send(
                UserModel::query()->whereIn('id', $chunk)->get(),
                new EventScheduleChangedNotification($eventId, $before, $after),
            );
        }
    }

    /**
     * Takes the notice due at $dueAt, if it still is, and decides what to tell and to whom. The
     * row stays locked meanwhile, so a second run of the same job finds nothing left to send.
     *
     * @return array{EventSchedule, EventSchedule, list<string>}|null
     */
    private function claim(string $eventId, string $dueAt): ?array
    {
        $notice = EventChangeNoticeModel::query()->lockForUpdate()->find($eventId);
        // Sent already, or a later edit started the wait again and queued its own job
        if (! $notice instanceof EventChangeNoticeModel || ! $notice->due_at instanceof Carbon || ! $notice->due_at->equalTo(Carbon::parse($dueAt))) {
            return null;
        }

        $notice->due_at = null;
        $event = EventModel::query()->find($eventId);
        if (! $event instanceof EventModel || ! $event->is_published || ! $event->end_date->isFuture()) {
            $notice->save();

            return null;
        }

        $before = $notice->notified();
        $after = new EventSchedule(
            DateTimeImmutable::createFromInterface($event->start_date),
            DateTimeImmutable::createFromInterface($event->end_date),
            $event->location,
        );
        if ($after->equals($before)) {
            $notice->save();

            return null;
        }

        $participants = $this->participants->participantsOf($eventId);
        if (! $participants->isRead()) {
            // What was last heard of stays: the next notice will carry this change too
            $notice->save();
            Log::warning('Event change notice not sent: its participants could not be read', ['event_id' => $eventId]);

            return null;
        }

        $notice->notify($after);
        $notice->save();

        return $participants->userIds === [] ? null : [$before, $after, $participants->userIds];
    }
}
