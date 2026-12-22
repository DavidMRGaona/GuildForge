<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\PeriodActivities;

use App\Application\PeriodActivities\DTOs\ActivityAttendanceDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Application\PeriodActivities\Enums\PeriodActivitiesOutcome;
use App\Domain\PeriodActivities\PeriodActivityKind;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Support\PeriodActivities\FakePeriodActivities;

/** The double consumers test with answers as the core's reader does */
final class FakePeriodActivitiesTest extends TestCase
{
    public function test_it_answers_what_each_source_was_given_within_the_period(): void
    {
        $fake = (new FakePeriodActivities)
            ->read('core.event', 'Eventos', [$this->event('1', '2026-05-16'), $this->event('2', '2027-01-01')])
            ->failed('game-tables.table', 'Partidas')
            ->unavailable('tournaments')
            ->inactive('venue-bookings')
            ->uninstalled('Torneos');
        $period = new ActivityPeriod(new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2027-01-01'));

        $result = $fake->activities($period);

        $this->assertSame([$period], $fake->asked);
        $this->assertSame(['1'], array_map(static fn (PeriodActivityDTO $activity): string => $activity->id, $result->find('core.event')->activities ?? []));
        $this->assertSame(PeriodActivitiesOutcome::Failed, $result->outcomeOf('game-tables.table'));
        $this->assertSame(PeriodActivitiesOutcome::Failed, $result->outcomeOf('tournaments.tournament'));
        $this->assertSame(PeriodActivitiesOutcome::Missing, $result->outcomeOf('venue-bookings.workshop'));
        $this->assertSame(['venue-bookings'], $result->inactiveModules);
        $this->assertSame(['Torneos'], $result->uninstalledModules);
        $this->assertFalse($result->isComplete());
    }

    public function test_it_can_stand_for_modules_that_cannot_be_read(): void
    {
        $period = new ActivityPeriod(new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2027-01-01'));

        $result = (new FakePeriodActivities)->modulesUnreadable()->activities($period);

        $this->assertFalse($result->isComplete());
        $this->assertSame(PeriodActivitiesOutcome::Failed, $result->outcomeOf('game-tables.table'));
    }

    private function event(string $id, string $day): PeriodActivityDTO
    {
        $startsAt = new DateTimeImmutable($day);

        return new PeriodActivityDTO($id, PeriodActivityKind::Event, 'Jornadas', $startsAt, $startsAt, ActivityAttendanceDTO::unknown(), null);
    }
}
