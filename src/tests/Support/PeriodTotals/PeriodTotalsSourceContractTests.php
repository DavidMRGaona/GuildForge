<?php

declare(strict_types=1);

namespace Tests\Support\PeriodTotals;

use App\Application\PeriodTotals\Contracts\PeriodTotalsSourceInterface;
use App\Application\PeriodTotals\DTOs\PeriodTotalDTO;
use App\Application\PeriodTotals\Services\PeriodTotalsInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use App\Domain\SiteBlocks\ValueObjects\SiteBlockKey;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * What every period totals source must do (core#1333). Extend PeriodTotalsSourceTestCase, which
 * enables the module before each test, and say how to build the source and what it counts:
 *
 *     final class ForumPeriodTotalsSourceTest extends PeriodTotalsSourceTestCase
 *     {
 *         protected ?string $moduleName = 'forum';
 *
 *         protected function periodTotalsSource(): PeriodTotalsSourceInterface
 *         {
 *             return $this->app->make(ForumPeriodTotalsSource::class);
 *         }
 *
 *         protected function createCountedInPeriodTotals(DateTimeImmutable $at): void
 *         {
 *             $this->discussionWithAPost($at);
 *         }
 *
 *         protected function createUncountedInPeriodTotals(DateTimeImmutable $at): void
 *         {
 *             $this->deletedPost($at);
 *             $this->postHiddenByModeration($at);
 *         }
 *     }
 *
 * The test methods start with `test_period_totals` so they never clash with the class's own.
 */
trait PeriodTotalsSourceContractTests
{
    /** The source under test, built from the container as the core builds it */
    abstract protected function periodTotalsSource(): PeriodTotalsSourceInterface;

    /** The module that registers the source */
    abstract protected function periodTotalsSourceOwner(): string;

    /**
     * Creates something that counts at that instant, so at least one total goes up each time. Better
     * what no page would show (an anonymous answer, a restricted category), as its title and text
     * distinctive ones.
     */
    abstract protected function createCountedInPeriodTotals(DateTimeImmutable $at): void;

    /** Creates, at that instant, one of each thing that must not count (a draft, something deleted) */
    abstract protected function createUncountedInPeriodTotals(DateTimeImmutable $at): void;

    public function test_period_totals_source_type_belongs_to_its_owner(): void
    {
        $source = $this->periodTotalsSource();

        $this->assertSame($this->periodTotalsSourceOwner(), SiteBlockKey::tryFrom($source->type())?->owner(), 'The type must be `<module>.<thing>`, with the module that registers it.');
        $this->assertNotSame('', trim($source->label()), 'The source needs a label.');
    }

    public function test_period_totals_source_is_registered_and_read_by_the_core(): void
    {
        $this->createCountedInPeriodTotals($this->periodTotalsWallTime('2026-05-16 17:00'));
        $source = $this->periodTotalsSource();

        $result = $this->app->make(PeriodTotalsInterface::class)->totals($this->periodTotalsYear())->find($source->type());

        $this->assertNotNull($result, 'Return the class from registerPeriodTotalsSources().');
        $this->assertTrue($result->isRead(), 'The core could not read it: see the warning in the log.');
        $this->assertSame($source->label(), $result->label);
        $this->assertEquals($source->totals($this->periodTotalsYear()), $result->totals);
        $this->assertGreaterThan(0, $this->sumOfPeriodTotals($result->totals), 'What counts was not counted.');
    }

    /** Also what keeps a title, a name or a date out of a key or a label: they never depend on the data */
    public function test_period_totals_of_an_empty_period_are_the_same_ones_at_zero(): void
    {
        $this->createCountedInPeriodTotals($this->periodTotalsWallTime('2026-05-16 17:00'));
        $this->createCountedInPeriodTotals($this->periodTotalsWallTime('2026-06-20 17:00'));

        $empty = $this->periodTotalsSource()->totals(
            new ActivityPeriod($this->periodTotalsWallTime('1990-01-01 00:00'), $this->periodTotalsWallTime('1991-01-01 00:00')),
        );

        $this->assertSame(0, $this->sumOfPeriodTotals($empty), 'Something outside the period was counted.');
        $this->assertSame(
            array_column($empty, 'label', 'key'),
            array_column($this->periodTotalsSource()->totals($this->periodTotalsYear()), 'label', 'key'),
            'The totals, their names and their order are always the same: a period with nothing in it gives zeros, never an empty list.',
        );
    }

    /** What people call «2026» starts at midnight on their clocks, whatever zone the dates are stored in */
    public function test_period_totals_count_from_the_start_of_the_period_up_to_its_end(): void
    {
        $this->createCountedInPeriodTotals($this->periodTotalsWallTime('2025-12-31 23:30'));
        $this->createCountedInPeriodTotals($this->periodTotalsWallTime('2027-01-01 00:00'));
        $this->assertSame(0, $this->sumOfPeriodTotalsNow(), 'Something before the period, or at the instant it ends, was counted.');

        $this->createCountedInPeriodTotals($this->periodTotalsWallTime('2026-01-01 00:00'));
        $withTheFirst = $this->sumOfPeriodTotalsNow();
        $this->assertGreaterThan(0, $withTheFirst, 'What happens at the instant the period starts belongs to it.');

        $this->createCountedInPeriodTotals($this->periodTotalsWallTime('2026-12-31 23:30'));
        $this->assertGreaterThan($withTheFirst, $this->sumOfPeriodTotalsNow(), 'The last hour of the year people see belongs to it.');
    }

    public function test_period_totals_leave_out_what_does_not_count(): void
    {
        $at = $this->periodTotalsWallTime('2026-05-16 17:00');
        $this->createCountedInPeriodTotals($at);
        $counted = $this->periodTotalsSource()->totals($this->periodTotalsYear());

        $this->createUncountedInPeriodTotals($at);

        $this->assertEquals($counted, $this->periodTotalsSource()->totals($this->periodTotalsYear()));
    }

    /** They are asked from queued jobs: nobody is signed in there, and the figures must be those anybody gets */
    public function test_period_totals_are_the_same_for_everybody(): void
    {
        $at = $this->periodTotalsWallTime('2026-05-16 17:00');
        $this->createCountedInPeriodTotals($at);
        $this->createUncountedInPeriodTotals($at);
        // Creating them may have signed somebody in
        Auth::forgetGuards();
        $this->assertGuest();
        $asNobody = $this->periodTotalsSource()->totals($this->periodTotalsYear());
        $this->assertGreaterThan(0, $this->sumOfPeriodTotals($asNobody), 'With nobody signed in, what counts was not counted.');

        $viewers = [
            'a signed-in account' => UserModel::factory()->create(),
            'an administrator' => UserModel::factory()->admin()->create(),
        ];

        foreach ($viewers as $who => $viewer) {
            $this->actingAs($viewer);

            $this->assertEquals($asNobody, $this->periodTotalsSource()->totals($this->periodTotalsYear()), "The totals change for {$who}.");
        }
    }

    /** A year holds thousands of posts: count them in the database */
    public function test_period_totals_take_no_more_queries_when_there_is_more(): void
    {
        $at = $this->periodTotalsWallTime('2026-05-16 17:00');
        $this->createCountedInPeriodTotals($at);
        $this->createCountedInPeriodTotals($at);
        // Whatever is read once and remembered (settings, say) is read here
        $this->sumOfPeriodTotalsNow();
        $withTwo = $this->queriesOfPeriodTotals();

        $this->createCountedInPeriodTotals($at);
        $this->createCountedInPeriodTotals($at);
        $this->createCountedInPeriodTotals($at);

        $this->assertLessThanOrEqual($withTwo, $this->queriesOfPeriodTotals(), 'The source queries once per thing it counts.');
    }

    private function queriesOfPeriodTotals(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $this->sumOfPeriodTotalsNow();

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    }

    private function sumOfPeriodTotalsNow(): int
    {
        return $this->sumOfPeriodTotals($this->periodTotalsSource()->totals($this->periodTotalsYear()));
    }

    /**
     * @param  list<PeriodTotalDTO>  $totals
     */
    private function sumOfPeriodTotals(array $totals): int
    {
        return array_sum(array_column($totals, 'count'));
    }

    /** 2026 as people see it: `[1 January 2026, 1 January 2027)` in the display zone */
    private function periodTotalsYear(): ActivityPeriod
    {
        return new ActivityPeriod($this->periodTotalsWallTime('2026-01-01 00:00'), $this->periodTotalsWallTime('2027-01-01 00:00'));
    }

    private function periodTotalsWallTime(string $wallTime): DateTimeImmutable
    {
        return $this->app->make(TimezoneServiceInterface::class)->fromDisplayWallTime($wallTime);
    }
}
