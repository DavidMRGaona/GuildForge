<?php

declare(strict_types=1);

namespace App\Domain\EventChanges;

use DateTimeImmutable;

/**
 * When and where an event takes place, as far as whoever goes is concerned (core#1027). Instants
 * are compared to the minute, since the panel's pickers drop seconds; a place is trimmed and a
 * blank one is no place.
 */
final readonly class EventSchedule
{
    public ?string $location;

    public function __construct(
        public DateTimeImmutable $start,
        public DateTimeImmutable $end,
        ?string $location,
    ) {
        $location = $location !== null ? trim($location) : null;
        $this->location = $location !== null && $location !== '' ? $location : null;
    }

    /**
     * What is different from $before, in the order notices list it.
     *
     * @return list<EventScheduleField>
     */
    public function changesFrom(self $before): array
    {
        $changes = [];

        if (! $this->sameMinute($this->start, $before->start)) {
            $changes[] = EventScheduleField::Start;
        }

        if (! $this->sameMinute($this->end, $before->end)) {
            $changes[] = EventScheduleField::End;
        }

        if ($this->location !== $before->location) {
            $changes[] = EventScheduleField::Location;
        }

        return $changes;
    }

    public function equals(self $other): bool
    {
        return $this->changesFrom($other) === [];
    }

    private function sameMinute(DateTimeImmutable $one, DateTimeImmutable $other): bool
    {
        return intdiv($one->getTimestamp(), 60) === intdiv($other->getTimestamp(), 60);
    }
}
