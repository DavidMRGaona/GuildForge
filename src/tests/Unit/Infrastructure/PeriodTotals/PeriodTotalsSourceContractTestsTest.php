<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\PeriodTotals;

use App\Application\PeriodTotals\Contracts\PeriodTotalsSourceInterface;
use App\Application\PeriodTotals\DTOs\PeriodTotalDTO;
use App\Application\PeriodTotals\Services\PeriodTotalsSourceRegistryInterface;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use Closure;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\ExpectationFailedException;
use Tests\Support\PeriodTotals\PeriodTotalsSourceContractTests;
use Tests\TestCase;

/** The contract checks module sources run: a source that keeps it passes them all, and each way of breaking it is caught */
final class PeriodTotalsSourceContractTestsTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PeriodTotalsSourceContractTests;

    /** @var list<DateTimeImmutable> */
    private array $counted = [];

    /** @var list<DateTimeImmutable> */
    private array $uncounted = [];

    /** @var Closure(ActivityPeriod, list<DateTimeImmutable>, list<DateTimeImmutable>): list<PeriodTotalDTO> */
    private Closure $answer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->answer = static fn (ActivityPeriod $period, array $counted): array => [self::posts(self::within($period, $counted))];
        $this->app->bind('example.source', fn (): PeriodTotalsSourceInterface => $this->periodTotalsSource());
        $this->app->make(PeriodTotalsSourceRegistryInterface::class)->register('example.source', 'example-module');
    }

    /**
     * @return iterable<string, array{string, Closure(ActivityPeriod, list<DateTimeImmutable>, list<DateTimeImmutable>): list<PeriodTotalDTO>}>
     */
    public static function sourcesThatBreakTheContract(): iterable
    {
        yield 'only for whoever is signed in' => [
            'test_period_totals_are_the_same_for_everybody',
            static fn (ActivityPeriod $period, array $counted): array => [self::posts(Auth::check() ? self::within($period, $counted) : 0)],
        ];
        yield 'more for whoever is signed in' => [
            'test_period_totals_are_the_same_for_everybody',
            static fn (ActivityPeriod $period, array $counted, array $uncounted): array => [self::posts(self::within($period, Auth::check() ? [...$counted, ...$uncounted] : $counted))],
        ];
        yield 'an empty list when there is nothing' => [
            'test_period_totals_of_an_empty_period_are_the_same_ones_at_zero',
            static fn (ActivityPeriod $period, array $counted): array => self::within($period, $counted) === 0 ? [] : [self::posts(self::within($period, $counted))],
        ];
        yield 'one total per thing, named after it' => [
            'test_period_totals_of_an_empty_period_are_the_same_ones_at_zero',
            static fn (ActivityPeriod $period, array $counted): array => [
                self::posts(self::within($period, $counted)),
                ...(self::within($period, $counted) === 0 ? [] : [new PeriodTotalDTO('party', '¿Qué día quedamos?', 1)]),
            ],
        ];
        yield 'whatever the period' => [
            'test_period_totals_of_an_empty_period_are_the_same_ones_at_zero',
            static fn (ActivityPeriod $period, array $counted): array => [self::posts(count($counted))],
        ];
        yield 'the end of the period too' => [
            'test_period_totals_count_from_the_start_of_the_period_up_to_its_end',
            static fn (ActivityPeriod $period, array $counted): array => [self::posts(count(array_filter($counted, static fn (DateTimeImmutable $at): bool => $at >= $period->start && $at <= $period->end)))],
        ];
        yield 'not the start of the period' => [
            'test_period_totals_count_from_the_start_of_the_period_up_to_its_end',
            static fn (ActivityPeriod $period, array $counted): array => [self::posts(count(array_filter($counted, static fn (DateTimeImmutable $at): bool => $at > $period->start && $at < $period->end)))],
        ];
        yield 'what does not count' => [
            'test_period_totals_leave_out_what_does_not_count',
            static fn (ActivityPeriod $period, array $counted, array $uncounted): array => [self::posts(self::within($period, [...$counted, ...$uncounted]))],
        ];
        yield 'a query for each thing' => [
            'test_period_totals_take_no_more_queries_when_there_is_more',
            static function (ActivityPeriod $period, array $counted): array {
                foreach ($counted as $ignored) {
                    DB::select('select 1');
                }

                return [self::posts(self::within($period, $counted))];
            },
        ];
        yield 'a key twice' => [
            'test_period_totals_source_is_registered_and_read_by_the_core',
            static fn (ActivityPeriod $period, array $counted): array => [self::posts(1), self::posts(1)],
        ];
        yield 'nothing of what counts' => [
            'test_period_totals_source_is_registered_and_read_by_the_core',
            static fn (ActivityPeriod $period, array $counted): array => [self::posts(0)],
        ];
    }

    /**
     * @param  Closure(ActivityPeriod, list<DateTimeImmutable>, list<DateTimeImmutable>): list<PeriodTotalDTO>  $answer
     */
    #[DataProvider('sourcesThatBreakTheContract')]
    public function test_a_source_that_breaks_the_contract_is_caught(string $check, Closure $answer): void
    {
        $this->answer = $answer;

        $this->expectException(ExpectationFailedException::class);
        $this->{$check}();
    }

    protected function periodTotalsSource(): PeriodTotalsSourceInterface
    {
        return new readonly class(fn (ActivityPeriod $period): array => ($this->answer)($period, $this->counted, $this->uncounted)) implements PeriodTotalsSourceInterface
        {
            /**
             * @param  Closure(ActivityPeriod): mixed  $answer
             */
            public function __construct(private Closure $answer) {}

            public function type(): string
            {
                return 'example-module.thing';
            }

            public function label(): string
            {
                return 'Cosas de ejemplo';
            }

            public function totals(ActivityPeriod $period): array
            {
                return ($this->answer)($period);
            }
        };
    }

    protected function periodTotalsSourceOwner(): string
    {
        return 'example-module';
    }

    protected function createCountedInPeriodTotals(DateTimeImmutable $at): void
    {
        $this->counted[] = $at;
    }

    protected function createUncountedInPeriodTotals(DateTimeImmutable $at): void
    {
        $this->uncounted[] = $at;
    }

    /**
     * @param  array<DateTimeImmutable>  $instants
     */
    private static function within(ActivityPeriod $period, array $instants): int
    {
        return count(array_filter($instants, $period->contains(...)));
    }

    private static function posts(int $count): PeriodTotalDTO
    {
        return new PeriodTotalDTO('posts', 'Mensajes', $count);
    }
}
