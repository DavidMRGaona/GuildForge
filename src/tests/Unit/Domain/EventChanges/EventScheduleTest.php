<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\EventChanges;

use App\Domain\EventChanges\EventSchedule;
use App\Domain\EventChanges\EventScheduleField;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class EventScheduleTest extends TestCase
{
    #[Test]
    public function the_same_schedule_has_no_changes(): void
    {
        $this->assertSame([], $this->schedule()->changesFrom($this->schedule()));
        $this->assertTrue($this->schedule()->equals($this->schedule()));
    }

    #[Test]
    public function it_lists_what_changed_in_a_fixed_order(): void
    {
        $before = $this->schedule();
        $after = $this->schedule(start: '2027-01-09 17:00', end: '2027-01-09 23:00', location: 'Otro local');

        $this->assertSame(
            [EventScheduleField::Start, EventScheduleField::End, EventScheduleField::Location],
            $after->changesFrom($before),
        );
        $this->assertFalse($after->equals($before));
    }

    #[Test]
    public function the_same_instant_in_another_zone_is_no_change(): void
    {
        $utc = new EventSchedule(
            new DateTimeImmutable('2027-01-09 17:00', new DateTimeZone('UTC')),
            new DateTimeImmutable('2027-01-09 21:00', new DateTimeZone('UTC')),
            'Local',
        );

        $this->assertSame([], $utc->changesFrom($this->schedule(location: 'Local')));
    }

    #[Test]
    public function a_blank_place_is_no_place_and_spaces_around_it_do_not_count(): void
    {
        $this->assertNull($this->schedule(location: '   ')->location);
        $this->assertSame('Local', $this->schedule(location: "  Local\n")->location);
        $this->assertSame([], $this->schedule(location: '')->changesFrom($this->schedule(location: null)));
        $this->assertSame([], $this->schedule(location: ' Local ')->changesFrom($this->schedule(location: 'Local')));
        $this->assertSame(
            [EventScheduleField::Location],
            $this->schedule(location: 'Local')->changesFrom($this->schedule(location: null)),
        );
    }

    #[Test]
    public function seconds_do_not_count(): void
    {
        // The panel's pickers drop seconds: a stored 18:00:30 saved again as 18:00 is the same time
        $this->assertSame([], $this->schedule(start: '2027-01-09 18:00:59')->changesFrom($this->schedule()));
    }

    private function schedule(
        string $start = '2027-01-09 18:00',
        string $end = '2027-01-09 22:00',
        ?string $location = 'Local de la asociación',
    ): EventSchedule {
        $madrid = new DateTimeZone('Europe/Madrid');

        return new EventSchedule(new DateTimeImmutable($start, $madrid), new DateTimeImmutable($end, $madrid), $location);
    }
}
