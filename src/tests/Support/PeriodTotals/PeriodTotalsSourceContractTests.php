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
     * Creates, at that instant, something that counts in every total of the source (a discussion with
     * a post, a survey with an answer): a total nothing is created for is not checked at all. Better
     * what no page would show (an anonymous answer, a restricted category), each with a title of its
     * own.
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
        $this->travelPastPeriodTotalsYear();
        $this->createCountedInPeriodTotals($this->periodTotalsWallTime('2026-05-16 17:00'));
        $source = $this->periodTotalsSource();

        $result = $this->app->make(PeriodTotalsInterface::class)->totals($this->periodTotalsYear())->find($source->type());

        $this->assertNotNull($result, 'Return the class from registerPeriodTotalsSources().');
        $this->assertTrue($result->isRead(), 'The core could not read it: see the warning in the log.');
        $this->assertSame($source->label(), $result->label);
        $this->assertEquals($source->totals($this->periodTotalsYear()), $result->totals);
        $this->assertEveryPeriodTotalCounts($result->totals);
    }

    /**
     * What keeps a title, a name or a date out of a key or a label, which the core cannot see: they
     * are the same before there is anything to count, afterwards, and for a period with nothing in it
     */
    public function test_period_totals_and_their_names_never_depend_on_what_there_is_to_count(): void
    {
        $this->travelPastPeriodTotalsYear();
        $label = $this->periodTotalsSource()->label();
        $names = $this->namesOfPeriodTotals($this->periodTotalsSource()->totals($this->periodTotalsYear()));

        $this->createCountedInPeriodTotals($this->periodTotalsWallTime('2026-05-16 17:00'));
        $this->createCountedInPeriodTotals($this->periodTotalsWallTime('2026-06-20 17:00'));
        $empty = $this->periodTotalsSource()->totals($this->periodTotalsBetween('1990-01-01', '1991-01-01'));

        $message = 'The totals, their names and their order are written in the code: they never change with what there is to count, and a period with nothing in it gives zeros, never an empty list.';
        $this->assertSame($names, $this->namesOfPeriodTotals($this->periodTotalsSource()->totals($this->periodTotalsYear())), $message);
        $this->assertSame($names, $this->namesOfPeriodTotals($empty), $message);
        $this->assertSame($label, $this->periodTotalsSource()->label(), 'The name of the source never changes with what there is to count.');
        $this->assertNoPeriodTotalCounts($empty, 'Something outside the period was counted.');
    }

    /**
     * What people call «2026» starts at midnight on their clocks, whatever zone the dates are stored
     * in. Each total is looked at on its own: a mistake in one hides behind the others in a sum.
     */
    public function test_period_totals_count_what_happens_at_the_first_instant_of_the_period(): void
    {
        $this->travelPastPeriodTotalsYear();
        $this->createCountedInPeriodTotals($this->periodTotalsWallTime('2026-01-01 00:00'));

        $around = $this->periodTotalsSource()->totals($this->periodTotalsBetween('2025-12-01', '2026-02-01'));

        $this->assertEveryPeriodTotalCounts($around);
        $this->assertEquals($around, $this->periodTotalsSource()->totals($this->periodTotalsYear()), 'What happens at the instant the period starts belongs to it, in every total.');
        $this->assertNoPeriodTotalCounts(
            $this->periodTotalsSource()->totals($this->periodTotalsBetween('2025-01-01', '2026-01-01')),
            'What happens at the instant the period ends belongs to the next one, in every total.',
        );
    }

    public function test_period_totals_count_the_last_hour_of_the_period(): void
    {
        $this->travelPastPeriodTotalsYear();
        $this->createCountedInPeriodTotals($this->periodTotalsWallTime('2026-12-31 23:30'));

        $around = $this->periodTotalsSource()->totals($this->periodTotalsBetween('2026-12-01', '2027-02-01'));

        $this->assertEveryPeriodTotalCounts($around);
        $this->assertEquals($around, $this->periodTotalsSource()->totals($this->periodTotalsYear()), 'The last hour of the year people see belongs to it, in every total.');
        $this->assertNoPeriodTotalCounts(
            $this->periodTotalsSource()->totals($this->periodTotalsBetween('2027-01-01', '2028-01-01')),
            'What happened before the period was counted.',
        );
    }

    public function test_period_totals_leave_out_what_does_not_count(): void
    {
        $this->travelPastPeriodTotalsYear();
        $at = $this->periodTotalsWallTime('2026-05-16 17:00');
        $this->createCountedInPeriodTotals($at);
        $counted = $this->periodTotalsSource()->totals($this->periodTotalsYear());

        $this->createUncountedInPeriodTotals($at);

        $this->assertEquals($counted, $this->periodTotalsSource()->totals($this->periodTotalsYear()));
    }

    /** They are asked from queued jobs: nobody is signed in there, and the figures must be those anybody gets */
    public function test_period_totals_are_the_same_for_everybody(): void
    {
        $this->travelPastPeriodTotalsYear();
        $at = $this->periodTotalsWallTime('2026-05-16 17:00');
        $this->createCountedInPeriodTotals($at);
        $this->createUncountedInPeriodTotals($at);
        // Creating them may have signed somebody in
        Auth::forgetGuards();
        $this->assertGuest();
        $asNobody = $this->periodTotalsSource()->totals($this->periodTotalsYear());
        $this->assertEveryPeriodTotalCounts($asNobody);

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
        $this->travelPastPeriodTotalsYear();
        $at = $this->periodTotalsWallTime('2026-05-16 17:00');
        $this->createCountedInPeriodTotals($at);
        $this->createCountedInPeriodTotals($at);
        // Whatever is read once and remembered (settings, say) is read here
        $this->periodTotalsSource()->totals($this->periodTotalsYear());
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
            $this->periodTotalsSource()->totals($this->periodTotalsYear());

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    }

    /**
     * @param  list<PeriodTotalDTO>  $totals
     */
    private function assertEveryPeriodTotalCounts(array $totals): void
    {
        foreach ($totals as $total) {
            $this->assertGreaterThan(0, $total->count, "What was created is not counted in «{$total->key}»: create something that counts in every total.");
        }
    }

    /**
     * @param  list<PeriodTotalDTO>  $totals
     */
    private function assertNoPeriodTotalCounts(array $totals, string $message): void
    {
        $this->assertSame([], array_filter(array_column($totals, 'count', 'key')), $message);
    }

    /**
     * @param  list<PeriodTotalDTO>  $totals
     * @return list<array{string, string}>
     */
    private function namesOfPeriodTotals(array $totals): array
    {
        return array_map(static fn (PeriodTotalDTO $total): array => [$total->key, $total->label], $totals);
    }

    /**
     * The year the checks use is over, whatever day they run: a source that counts up to now would
     * otherwise pass or fail depending on it.
     */
    private function travelPastPeriodTotalsYear(): void
    {
        $this->travelTo($this->periodTotalsWallTime('2028-06-15 12:00'));
    }

    /** 2026 as people see it: `[1 January 2026, 1 January 2027)` in the display zone */
    private function periodTotalsYear(): ActivityPeriod
    {
        return $this->periodTotalsBetween('2026-01-01', '2027-01-01');
    }

    /** From the midnight people see of one day up to that of another */
    private function periodTotalsBetween(string $from, string $to): ActivityPeriod
    {
        return new ActivityPeriod($this->periodTotalsWallTime($from.' 00:00'), $this->periodTotalsWallTime($to.' 00:00'));
    }

    private function periodTotalsWallTime(string $wallTime): DateTimeImmutable
    {
        return $this->app->make(TimezoneServiceInterface::class)->fromDisplayWallTime($wallTime);
    }
}
