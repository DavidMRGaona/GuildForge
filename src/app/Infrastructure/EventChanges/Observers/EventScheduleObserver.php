<?php

declare(strict_types=1);

namespace App\Infrastructure\EventChanges\Observers;

use App\Application\EventChanges\Services\EventScheduleNoticesInterface;
use App\Application\SiteNotifications\Services\SiteNotificationServiceInterface;
use App\Domain\EventChanges\EventSchedule;
use App\Infrastructure\EventChanges\EventMailSubject;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * Watches the date, time and place of every event, whoever saves it (core#1027): each change raises
 * the calendar feeds' SEQUENCE in the same save, and a change of a published event is handed to the
 * notices. Services are resolved per call: the observer is built once and outlives requests.
 */
final class EventScheduleObserver
{
    private const array FIELDS = ['start_date', 'end_date', 'location'];

    public function updating(EventModel $event): void
    {
        if (! $event->isDirty(self::FIELDS)) {
            return;
        }

        // A model created in this request may not hold the column's default yet
        $current = $event->getAttributes()['schedule_sequence']
            ?? $event->newQuery()->whereKey($event->getKey())->value('schedule_sequence');
        $event->schedule_sequence = (is_numeric($current) ? (int) $current : 0) + 1;
    }

    public function updated(EventModel $event): void
    {
        // Published before and after: a draft has nobody to tell, publishing is no change of plans
        if (! $event->wasChanged(self::FIELDS) || ! $event->is_published || $event->getOriginal('is_published') !== true) {
            return;
        }

        app(EventScheduleNoticesInterface::class)->recordChange(
            (string) $event->id,
            $this->schedule($event->getOriginal('start_date'), $event->getOriginal('end_date'), $event->getOriginal('location')),
            $this->schedule($event->start_date, $event->end_date, $event->location),
        );
    }

    /** Its notices in the bell and whoever muted them go with the event (one call forgets both) */
    public function deleted(EventModel $event): void
    {
        app(SiteNotificationServiceInterface::class)->forgetSubject(EventMailSubject::TYPE, (string) $event->id);
    }

    private function schedule(mixed $start, mixed $end, mixed $location): EventSchedule
    {
        return new EventSchedule($this->instant($start), $this->instant($end), is_string($location) ? $location : null);
    }

    private function instant(mixed $value): DateTimeImmutable
    {
        return $value instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($value) : new DateTimeImmutable((string) $value);
    }
}
