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

    private const string FOR_EVERYBODY = 'test_period_totals_are_the_same_for_everybody';

    private const string NAMES = 'test_period_totals_and_their_names_never_depend_on_what_there_is_to_count';

    private const string FIRST_INSTANT = 'test_period_totals_count_what_happens_at_the_first_instant_of_the_period';

    private const string LAST_HOUR = 'test_period_totals_count_the_last_hour_of_the_period';

    private const string READ_BY_THE_CORE = 'test_period_totals_source_is_registered_and_read_by_the_core';

    private const string TYPE_AND_LABEL = 'test_period_totals_source_type_belongs_to_its_owner';

    private string $type = 'example-module.thing';

    /** @var Closure(list<DateTimeImmutable>): string */
    private Closure $label;

    /** @var list<DateTimeImmutable> */
    private array $counted = [];

    /** @var list<DateTimeImmutable> */
    private array $uncounted = [];

    /** @var Closure(ActivityPeriod, list<DateTimeImmutable>, list<DateTimeImmutable>): mixed */
    private Closure $answer;

    /** @var (Closure(ActivityPeriod, list<DateTimeImmutable>, list<DateTimeImmutable>): mixed)|null What the class the module registered answers, when it is not the one under test */
    private ?Closure $registeredAnswer = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->label = static fn (): string => 'Cosas de ejemplo';
        $this->answer = static fn (ActivityPeriod $period, array $counted): array => self::two(self::within($period, $counted));
        $this->app->bind('example.source', fn (): PeriodTotalsSourceInterface => $this->sourceAnswering($this->registeredAnswer ?? $this->answer));
        $this->app->make(PeriodTotalsSourceRegistryInterface::class)->register('example.source', 'example-module');
    }

    /**
     * @return iterable<string, array{string, Closure(ActivityPeriod, list<DateTimeImmutable>, list<DateTimeImmutable>): mixed}>
     */
    public static function answersThatBreakTheContract(): iterable
    {
        yield 'only for whoever is signed in' => [
            self::FOR_EVERYBODY,
            static fn (ActivityPeriod $period, array $counted): array => self::two(Auth::check() ? self::within($period, $counted) : 0),
        ];
        yield 'more for whoever is signed in' => [
            self::FOR_EVERYBODY,
            static fn (ActivityPeriod $period, array $counted, array $uncounted): array => self::two(self::within($period, Auth::check() ? [...$counted, ...$uncounted] : $counted)),
        ];
        yield 'an empty list when there is nothing' => [
            self::NAMES,
            static fn (ActivityPeriod $period, array $counted): array => self::within($period, $counted) === 0 ? [] : self::two(self::within($period, $counted)),
        ];
        // These three give the same names for any period, also an empty one: only what there is changes them
        yield 'one total per thing, named after it' => [
            self::NAMES,
            static fn (ActivityPeriod $period, array $counted): array => [
                ...self::two(self::within($period, $counted)),
                ...array_map(
                    static fn (int $number): PeriodTotalDTO => new PeriodTotalDTO('thing_'.$number, 'Encuesta secreta número '.$number, self::within($period, [$counted[$number]])),
                    array_keys($counted),
                ),
            ],
        ];
        yield 'the title of the last thing in a name' => [
            self::NAMES,
            static fn (ActivityPeriod $period, array $counted): array => [
                new PeriodTotalDTO('posts', trim('Mensajes, el último: '.(array_key_last($counted) === null ? '' : 'Mensaje número '.array_key_last($counted))), self::within($period, $counted)),
            ],
        ];
        yield 'the date of the last thing in a name' => [
            self::NAMES,
            static fn (ActivityPeriod $period, array $counted): array => [
                new PeriodTotalDTO('posts', 'Mensajes hasta el '.(array_last($counted)?->format('d/m/Y') ?? 'final'), self::within($period, $counted)),
            ],
        ];
        yield 'a key that depends on what there is' => [
            self::NAMES,
            static fn (ActivityPeriod $period, array $counted): array => [new PeriodTotalDTO($counted === [] ? 'none' : 'some', 'Mensajes', self::within($period, $counted))],
        ];
        yield 'the year of the period in a name' => [
            self::NAMES,
            static fn (ActivityPeriod $period, array $counted): array => [new PeriodTotalDTO('posts', 'Mensajes desde el '.$period->start->format('d/m/Y'), self::within($period, $counted))],
        ];
        yield 'whatever the period' => [
            self::NAMES,
            static fn (ActivityPeriod $period, array $counted): array => self::two(count($counted)),
        ];
        yield 'the end of the period too, in one of its totals' => [
            self::FIRST_INSTANT,
            static fn (ActivityPeriod $period, array $counted): array => self::two(
                self::within($period, $counted),
                count(array_filter($counted, static fn (DateTimeImmutable $at): bool => $at >= $period->start && $at <= $period->end)),
            ),
        ];
        yield 'not the start of the period, in one of its totals' => [
            self::FIRST_INSTANT,
            static fn (ActivityPeriod $period, array $counted): array => self::two(
                self::within($period, $counted),
                count(array_filter($counted, static fn (DateTimeImmutable $at): bool => $at > $period->start && $at < $period->end)),
            ),
        ];
        yield 'not the last hour of the period, in one of its totals' => [
            self::LAST_HOUR,
            static fn (ActivityPeriod $period, array $counted): array => self::two(
                self::within($period, $counted),
                count(array_filter($counted, static fn (DateTimeImmutable $at): bool => $at >= $period->start && $at < $period->end->modify('-1 hour'))),
            ),
        ];
        yield 'everything there was before too, in one of its totals' => [
            self::LAST_HOUR,
            static fn (ActivityPeriod $period, array $counted): array => self::two(
                self::within($period, $counted),
                count(array_filter($counted, static fn (DateTimeImmutable $at): bool => $at < $period->end)),
            ),
        ];
        yield 'a total that is always 0' => [
            self::READ_BY_THE_CORE,
            static fn (ActivityPeriod $period, array $counted): array => self::two(self::within($period, $counted), 0),
        ];
        yield 'what does not count' => [
            'test_period_totals_leave_out_what_does_not_count',
            static fn (ActivityPeriod $period, array $counted, array $uncounted): array => self::two(self::within($period, [...$counted, ...$uncounted])),
        ];
        yield 'a query for each thing' => [
            'test_period_totals_take_no_more_queries_when_there_is_more',
            static function (ActivityPeriod $period, array $counted): array {
                foreach ($counted as $ignored) {
                    DB::select('select 1');
                }

                return self::two(self::within($period, $counted));
            },
        ];
        yield 'a key twice' => [
            self::READ_BY_THE_CORE,
            static fn (): array => [...self::two(1), ...self::two(1)],
        ];
    }

    /**
     * @param  Closure(ActivityPeriod, list<DateTimeImmutable>, list<DateTimeImmutable>): mixed  $answer
     */
    #[DataProvider('answersThatBreakTheContract')]
    public function test_an_answer_that_breaks_the_contract_is_caught(string $check, Closure $answer): void
    {
        $this->answer = $answer;

        $this->assertCaught($check);
    }

    public function test_a_type_of_somebody_else_is_caught(): void
    {
        $this->type = 'other-module.thing';

        $this->assertCaught(self::TYPE_AND_LABEL);
    }

    public function test_a_source_without_a_name_is_caught(): void
    {
        $this->label = static fn (): string => ' ';

        $this->assertCaught(self::TYPE_AND_LABEL);
    }

    public function test_a_name_of_the_source_that_depends_on_what_there_is_is_caught(): void
    {
        $this->label = static fn (array $counted): string => 'Cosas hasta el '.(array_last($counted)?->format('d/m/Y') ?? 'final');

        $this->assertCaught(self::NAMES);
    }

    public function test_a_module_that_registers_another_source_is_caught(): void
    {
        $this->registeredAnswer = static fn (ActivityPeriod $period, array $counted): array => self::two(self::within($period, $counted) + 1);

        $this->assertCaught(self::READ_BY_THE_CORE);
    }

    /** A source may leave out what has not happened yet: whatever day the checks run, the year they use is over */
    public function test_a_source_that_counts_up_to_now_passes_whatever_the_day(): void
    {
        $this->answer = static fn (ActivityPeriod $period, array $counted): array => self::two(self::within($period, array_filter($counted, static fn (DateTimeImmutable $at): bool => $at <= now())));

        $this->travelTo(new DateTimeImmutable('2020-06-15 12:00'), fn () => $this->{self::LAST_HOUR}());
    }

    protected function periodTotalsSource(): PeriodTotalsSourceInterface
    {
        return $this->sourceAnswering($this->answer);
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

    private function assertCaught(string $check): void
    {
        $this->expectException(ExpectationFailedException::class);
        $this->{$check}();
    }

    /**
     * @param  Closure(ActivityPeriod, list<DateTimeImmutable>, list<DateTimeImmutable>): mixed  $answer
     */
    private function sourceAnswering(Closure $answer): PeriodTotalsSourceInterface
    {
        return new readonly class($this->type, ($this->label)($this->counted), fn (ActivityPeriod $period): mixed => $answer($period, $this->counted, $this->uncounted)) implements PeriodTotalsSourceInterface
        {
            /**
             * @param  Closure(ActivityPeriod): mixed  $answer
             */
            public function __construct(private string $type, private string $label, private Closure $answer) {}

            public function type(): string
            {
                return $this->type;
            }

            public function label(): string
            {
                return $this->label;
            }

            public function totals(ActivityPeriod $period): array
            {
                return ($this->answer)($period);
            }
        };
    }

    /**
     * @param  array<DateTimeImmutable>  $instants
     */
    private static function within(ActivityPeriod $period, array $instants): int
    {
        return count(array_filter($instants, $period->contains(...)));
    }

    /**
     * As a real source: more than one total, so a mistake in one of them hides behind the other in a sum
     *
     * @return list<PeriodTotalDTO>
     */
    private static function two(int $posts, ?int $discussions = null): array
    {
        return [new PeriodTotalDTO('posts', 'Mensajes', $posts), new PeriodTotalDTO('discussions', 'Conversaciones', $discussions ?? $posts)];
    }
}
