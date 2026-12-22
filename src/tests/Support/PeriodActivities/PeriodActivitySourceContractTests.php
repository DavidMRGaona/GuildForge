<?php

declare(strict_types=1);

namespace Tests\Support\PeriodActivities;

use App\Application\PeriodActivities\Contracts\PeriodActivitySourceInterface;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Application\PeriodActivities\Services\PeriodActivitiesInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use App\Domain\PeriodActivities\ValueObjects\PeriodActivitySourceType;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What every period activity source must do (core#1021). Extend PeriodActivitySourceTestCase, which
 * enables the module before each test, and say how to build the source and its activities:
 *
 *     final class TablePeriodActivitySourceTest extends PeriodActivitySourceTestCase
 *     {
 *         protected ?string $moduleName = 'game-tables';
 *
 *         protected function periodActivitySource(): PeriodActivitySourceInterface
 *         {
 *             return $this->app->make(TablePeriodActivitySource::class);
 *         }
 *
 *         protected function createPeriodActivity(DateTimeImmutable $startsAt): string
 *         {
 *             return $this->publishedTable($startsAt)->id;
 *         }
 *
 *         protected function createUncountedPeriodActivity(DateTimeImmutable $startsAt): string
 *         {
 *             return $this->cancelledTable($startsAt)->id;
 *         }
 *     }
 *
 * The test methods start with `test_period_activit` so they never clash with the class's own.
 */
trait PeriodActivitySourceContractTests
{
    /** The source under test, built from the container as the core builds it */
    abstract protected function periodActivitySource(): PeriodActivitySourceInterface;

    /** The module that registers the source (`core` for the core's own) */
    abstract protected function periodActivitySourceOwner(): string;

    /** Creates an activity that counts and starts at that instant, with people if the source counts them; returns its id */
    abstract protected function createPeriodActivity(DateTimeImmutable $startsAt): string;

    /** Creates one that starts then and does not count (a draft, something cancelled); returns its id */
    abstract protected function createUncountedPeriodActivity(DateTimeImmutable $startsAt): string;

    public function test_period_activity_source_type_belongs_to_its_owner(): void
    {
        $source = $this->periodActivitySource();
        $type = PeriodActivitySourceType::tryFrom($source->type());

        $this->assertInstanceOf(PeriodActivitySourceType::class, $type, 'The type must be `<module>.<thing>`.');
        $this->assertSame($this->periodActivitySourceOwner(), $type->owner(), 'The type must start with the module that registers it.');
        $this->assertNotSame('', trim($source->label()), 'The source needs a label.');
    }

    public function test_period_activity_source_is_registered_and_read_by_the_core(): void
    {
        $id = $this->createPeriodActivity($this->wallTime('2026-05-16 17:00'));
        $source = $this->periodActivitySource();

        $result = $this->app->make(PeriodActivitiesInterface::class)->activities($this->year2026())->find($source->type());

        $this->assertNotNull($result, 'Return the class from registerPeriodActivitySources().');
        $this->assertTrue($result->isRead(), 'The core could not read it: see the warning in the log.');
        $this->assertSame($source->label(), $result->label);
        $this->assertContains($id, $this->idsOf($result->activities));
    }

    public function test_period_activities_start_in_the_period(): void
    {
        $first = $this->wallTime('2026-05-16 17:00');
        $second = $this->wallTime('2026-05-17 17:00');
        $firstId = $this->createPeriodActivity($first);
        $secondId = $this->createPeriodActivity($second);

        // From an instant that counts up to one that does not
        $activities = $this->periodActivitySource()->activities(new ActivityPeriod($first, $second));
        $ids = $this->idsOf($activities);

        $this->assertContains($firstId, $ids, 'An activity that starts when the period does belongs to it.');
        $this->assertNotContains($secondId, $ids, 'An activity that starts when the period ends belongs to the next one.');

        foreach ($activities as $activity) {
            if ($activity->id === $firstId) {
                $this->assertSame($first->getTimestamp(), $activity->startsAt->getTimestamp(), 'The start is an instant: check the zone it is read in.');
            }
        }
    }

    /** What people call «2026» starts at midnight on their clocks, whatever zone the dates are stored in */
    public function test_period_activities_at_the_edges_of_a_year_belong_to_the_year_people_see(): void
    {
        $lastOf2025 = $this->createPeriodActivity($this->wallTime('2025-12-31 23:30'));
        $firstOf2026 = $this->createPeriodActivity($this->wallTime('2026-01-01 00:00'));
        $lastOf2026 = $this->createPeriodActivity($this->wallTime('2026-12-31 23:30'));
        $firstOf2027 = $this->createPeriodActivity($this->wallTime('2027-01-01 00:00'));

        $ids = $this->idsOf($this->periodActivitySource()->activities($this->year2026()));

        $this->assertContains($firstOf2026, $ids);
        $this->assertContains($lastOf2026, $ids);
        $this->assertNotContains($lastOf2025, $ids);
        $this->assertNotContains($firstOf2027, $ids);
    }

    public function test_period_activities_leave_out_what_does_not_count(): void
    {
        $startsAt = $this->wallTime('2026-05-16 17:00');
        $counted = $this->createPeriodActivity($startsAt);
        $uncounted = $this->createUncountedPeriodActivity($startsAt);

        $ids = $this->idsOf($this->periodActivitySource()->activities($this->year2026()));

        $this->assertContains($counted, $ids);
        $this->assertNotContains($uncounted, $ids, 'Nothing in draft or cancelled is reported.');
    }

    public function test_period_activities_come_once_each(): void
    {
        $startsAt = $this->wallTime('2026-05-16 17:00');
        $created = [$this->createPeriodActivity($startsAt), $this->createPeriodActivity($startsAt), $this->createPeriodActivity($startsAt)];

        $ids = $this->idsOf($this->periodActivitySource()->activities($this->year2026()));

        $this->assertSame(array_values(array_unique($ids)), $ids, 'An activity came twice.');
        $this->assertSame([], array_values(array_diff($created, $ids)), 'An activity that counts is missing.');
    }

    public function test_period_activities_are_the_same_for_everybody(): void
    {
        $startsAt = $this->wallTime('2026-05-16 17:00');
        $this->createPeriodActivity($startsAt);
        $this->createUncountedPeriodActivity($startsAt);
        $asNobody = $this->periodActivitySource()->activities($this->year2026());

        $viewers = [
            'a signed-in account' => UserModel::factory()->create(),
            'an administrator' => UserModel::factory()->admin()->create(),
        ];

        foreach ($viewers as $who => $viewer) {
            $this->actingAs($viewer);

            $this->assertEquals($asNobody, $this->periodActivitySource()->activities($this->year2026()), "The activities change for {$who}.");
        }
    }

    /** The period decides, not the clock: dates relative to now, so it still tells in any year */
    public function test_period_activities_count_whether_they_are_over_or_still_to_come(): void
    {
        $now = new DateTimeImmutable;
        $past = $this->createPeriodActivity($now->modify('-10 days')->setTime(17, 0));
        $future = $this->createPeriodActivity($now->modify('+10 days')->setTime(17, 0));

        $ids = $this->idsOf($this->periodActivitySource()->activities(new ActivityPeriod($now->modify('-20 days'), $now->modify('+20 days'))));

        $this->assertContains($past, $ids, 'An activity already over is missing.');
        $this->assertContains($future, $ids, 'An activity still to come is missing: do not compare with now, the consumer chooses the period.');
    }

    /** A year holds hundreds of activities: read what each one needs in batches */
    public function test_period_activities_take_no_more_queries_when_there_are_more(): void
    {
        $startsAt = $this->wallTime('2026-05-16 17:00');
        $this->createPeriodActivity($startsAt);
        $this->createPeriodActivity($startsAt);
        // Whatever is read once and remembered (settings, say) is read here
        $this->periodActivitySource()->activities($this->year2026());
        $withTwo = $this->queriesOfTheSource();

        $this->createPeriodActivity($startsAt);
        $this->createPeriodActivity($startsAt);
        $this->createPeriodActivity($startsAt);

        $this->assertLessThanOrEqual($withTwo, $this->queriesOfTheSource(), 'The source queries once per activity: load relations in batches.');
    }

    public function test_period_activities_of_an_empty_period_are_none(): void
    {
        $this->createPeriodActivity($this->wallTime('2026-05-16 17:00'));

        $this->assertSame([], $this->periodActivitySource()->activities(
            new ActivityPeriod($this->wallTime('1990-01-01 00:00'), $this->wallTime('1991-01-01 00:00')),
        ));
    }

    private function queriesOfTheSource(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $this->periodActivitySource()->activities($this->year2026());

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    }

    /** 2026 as people see it: `[1 January 2026, 1 January 2027)` in the display zone */
    private function year2026(): ActivityPeriod
    {
        return new ActivityPeriod($this->wallTime('2026-01-01 00:00'), $this->wallTime('2027-01-01 00:00'));
    }

    private function wallTime(string $wallTime): DateTimeImmutable
    {
        return $this->app->make(TimezoneServiceInterface::class)->fromDisplayWallTime($wallTime);
    }

    /**
     * @param  list<PeriodActivityDTO>  $activities
     * @return list<string>
     */
    private function idsOf(array $activities): array
    {
        return array_map(static fn (PeriodActivityDTO $activity): string => $activity->id, $activities);
    }
}
