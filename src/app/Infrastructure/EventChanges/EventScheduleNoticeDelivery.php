<?php

declare(strict_types=1);

namespace App\Infrastructure\EventChanges;

use App\Application\EventParticipants\Services\EventParticipantsInterface;
use App\Domain\EventChanges\EventChangeNoticeRules;
use App\Domain\EventChanges\EventSchedule;
use App\Infrastructure\EventChanges\Jobs\NotifyEventScheduleChangeJob;
use App\Infrastructure\EventChanges\Models\EventChangeNoticeModel;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Support\DailyWarnings;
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
 *
 * When they cannot be read nobody is told, and the notice is due again later (core#1231), a bounded
 * number of times. Being due at a new time is what keeps it single: the job of an earlier try finds
 * nothing due at its own, and an edit meanwhile sets another time, so its notice carries both changes.
 */
final readonly class EventScheduleNoticeDelivery
{
    /** Accounts per query and per batch of notices */
    private const int CHUNK = 500;

    public const string WARNING_PREFIX = 'event_change_notices:warned:';

    public function __construct(
        private EventParticipantsInterface $participants,
        private DailyWarnings $warnings,
    ) {}

    /**
     * @param  int  $retries  how many tries were made after the first one
     */
    public function deliver(string $eventId, string $dueAt, int $retries = 0): void
    {
        $claimed = DB::transaction(fn (): ?array => $this->claim($eventId, $dueAt, $retries));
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
    private function claim(string $eventId, string $dueAt, int $retries): ?array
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

            // Somebody should have heard, had it been possible: said, unlike an event that just ended
            if ($retries > 0) {
                $this->giveUp($eventId, $event instanceof EventModel && ! $event->is_published ? 'event_unpublished' : 'event_ended');
            }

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
            $this->tryAgainLater($notice, $retries);

            return null;
        }

        $notice->notify($after);
        $notice->save();

        return $participants->userIds === [] ? null : [$before, $after, $participants->userIds];
    }

    /**
     * What was last heard of stays, so whichever notice goes out carries this change: the retry, the
     * one of an edit meanwhile or, with no retries left, the one of the next edit.
     */
    private function tryAgainLater(EventChangeNoticeModel $notice, int $retries): void
    {
        $wait = EventChangeNoticeRules::minutesToNextTry($retries);

        if ($wait === null) {
            $notice->save();
            $this->giveUp($notice->event_id, 'retries_exhausted');

            return;
        }

        $dueAt = now()->addMinutes($wait)->startOfSecond();
        $notice->due_at = $dueAt;
        $notice->save();

        dispatch(NotifyEventScheduleChangeJob::retry($retries + 1, $notice->event_id, $dueAt->toIso8601String()))
            ->delay($dueAt)
            ->afterCommit();

        // Once a day per event, whatever the tries. After the commit: a cache kept in the database
        // that fails would abort this transaction
        $eventId = $notice->event_id;
        DB::afterCommit(fn () => $this->warnings->warn($eventId, 'Event change notice not sent yet: its participants could not be read, it will be tried again', [
            'event_id' => $eventId,
            'reason' => 'participants_unreadable',
        ]));
    }

    private function giveUp(string $eventId, string $reason): void
    {
        DB::afterCommit(static fn () => Log::warning('Event change notice given up: nobody heard about the change', [
            'event_id' => $eventId,
            'reason' => $reason,
        ]));
    }
}
