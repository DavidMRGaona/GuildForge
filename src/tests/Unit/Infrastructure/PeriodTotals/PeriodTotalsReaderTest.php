<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\PeriodTotals;

use App\Application\Modules\DTOs\ModulesNotRunningDTO;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\PeriodActivities\Services\PeriodActivitiesInterface;
use App\Application\PeriodTotals\Contracts\PeriodTotalsSourceInterface;
use App\Application\PeriodTotals\DTOs\PeriodTotalDTO;
use App\Application\PeriodTotals\DTOs\PeriodTotalsResultDTO;
use App\Application\PeriodTotals\DTOs\PeriodTotalsSourceResultDTO;
use App\Application\PeriodTotals\Enums\PeriodTotalsOutcome;
use App\Application\PeriodTotals\Services\PeriodTotalsInterface;
use App\Application\PeriodTotals\Services\PeriodTotalsSourceRegistryInterface;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use App\Domain\PeriodTotals\Exceptions\InvalidPeriodTotalException;
use App\Infrastructure\PeriodTotals\PeriodTotalsReader;
use App\Infrastructure\PeriodTotals\PeriodTotalsSourceRegistry;
use App\Infrastructure\Support\DailyWarnings;
use Closure;
use DateTimeImmutable;
use Error;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Log;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Tests\Support\PeriodActivities\FakePeriodActivitySource;
use Tests\Support\PeriodTotals\FakePeriodTotalsSource;
use Tests\TestCase;
use TypeError;

final class PeriodTotalsReaderTest extends TestCase
{
    private PeriodTotalsSourceRegistry $registry;

    private Repository $cache;

    /** @var Closure(): ModulesNotRunningDTO What the installed modules answer when the reader asks about them */
    private Closure $modulesNotRunning;

    private int $bindings = 0;

    private MockInterface $log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = new PeriodTotalsSourceRegistry;
        $this->cache = new Repository(new ArrayStore);
        $this->modulesNotRunning = static fn (): ModulesNotRunningDTO => new ModulesNotRunningDTO([], []);
        $this->log = Log::spy();
    }

    public function test_the_reader_is_bound_once_per_request_or_job(): void
    {
        $reader = $this->app->make(PeriodTotalsInterface::class);

        $this->assertSame($reader, $this->app->make(PeriodTotalsInterface::class));
        $this->app->forgetScopedInstances();
        $this->assertNotSame($reader, $this->app->make(PeriodTotalsInterface::class));
    }

    public function test_the_core_offers_no_source_of_its_own(): void
    {
        $this->assertSame([], $this->app->make(PeriodTotalsSourceRegistryInterface::class)->all());
    }

    public function test_without_sources_the_answer_is_complete_and_every_type_is_missing(): void
    {
        $result = $this->read();

        $this->assertSame([], $result->sources);
        $this->assertTrue($result->isComplete());
        $this->assertNull($result->find('forum.activity'));
        $this->assertSame(PeriodTotalsOutcome::Missing, $result->outcomeOf('forum.activity'));
    }

    public function test_sources_come_sorted_by_type_and_totals_as_their_source_gives_them(): void
    {
        $this->register('surveys', new FakePeriodTotalsSource('surveys.survey', [$this->total('surveys', 2), $this->total('answers', 31)], label: 'Encuestas'));
        $this->register('forum', new FakePeriodTotalsSource('forum.activity', [$this->total('posts', 40), $this->total('discussions', 0)], label: 'Foro'));

        $result = $this->read();

        $this->assertSame(
            [['forum.activity', 'Foro', ['posts' => 40, 'discussions' => 0]], ['surveys.survey', 'Encuestas', ['surveys' => 2, 'answers' => 31]]],
            array_map(static fn (PeriodTotalsSourceResultDTO $source): array => [$source->type, $source->label, array_column($source->totals, 'count', 'key')], $result->sources),
        );
        $this->assertTrue($result->isComplete());
        $this->assertSame(PeriodTotalsOutcome::Read, $result->outcomeOf('forum.activity'));
        $this->log->shouldNotHaveReceived('warning');
    }

    public function test_a_source_is_asked_once_for_the_period_given(): void
    {
        $source = $this->register('forum', new FakePeriodTotalsSource('forum.activity'));
        $period = $this->year();

        $this->reader()->totals($period);

        $this->assertSame([$period], $source->asked);
    }

    public function test_the_same_key_in_two_sources_is_two_totals(): void
    {
        $this->register('forum', new FakePeriodTotalsSource('forum.activity', [$this->total('things', 1)]));
        $this->register('surveys', new FakePeriodTotalsSource('surveys.survey', [$this->total('things', 1)]));

        $this->assertTrue($this->read()->isComplete());
    }

    public function test_a_source_that_throws_fails_alone_without_its_message(): void
    {
        $this->register('forum', new FakePeriodTotalsSource('forum.activity', failure: new RuntimeException('ana@example.test'), label: 'Foro'));
        $this->register('surveys', new FakePeriodTotalsSource('surveys.survey'));

        $result = $this->read();
        $failed = $result->find('forum.activity');

        $this->assertSame(PeriodTotalsOutcome::Failed, $failed?->outcome);
        $this->assertSame('Foro', $failed->label);
        $this->assertSame([], $failed->totals);
        $this->assertTrue($result->find('surveys.survey')?->isRead());
        $this->assertFalse($result->isComplete());
        $this->assertWarnedOnce(['type' => 'forum.activity', 'module' => 'forum', 'reason' => 'threw', 'exception' => RuntimeException::class]);
    }

    /**
     * @return iterable<string, array{Closure(): mixed, string, class-string|null}>
     */
    public static function answersThatBreakTheContract(): iterable
    {
        $posts = static fn (int $count = 1): PeriodTotalDTO => new PeriodTotalDTO('posts', 'Mensajes', $count);

        yield 'something else in the list' => [static fn (): array => [$posts(), new stdClass], 'broke_contract', null];
        yield 'a map' => [static fn (): array => ['posts' => $posts()], 'broke_contract', null];
        // The likeliest mistake of a module: an Error, not an Exception
        yield 'not even a list' => [static fn (): ?array => null, 'threw', TypeError::class];
        yield 'nothing at all' => [static fn (): array => [], 'no_totals', null];
        yield 'a key twice' => [static fn (): array => [$posts(1), $posts(2)], 'repeated_key', null];
        yield 'fewer than none' => [static fn (): array => [$posts(-1)], 'negative_count', InvalidPeriodTotalException::class];
        yield 'an invalid key' => [static fn (): array => [new PeriodTotalDTO('¿Qué día quedamos?', 'Mensajes', 1)], 'invalid_key', InvalidPeriodTotalException::class];
        yield 'a blank name' => [static fn (): array => [new PeriodTotalDTO('posts', '', 1)], 'blank_label', InvalidPeriodTotalException::class];
    }

    /**
     * @param  Closure(): mixed  $answer
     * @param  class-string|null  $exception
     */
    #[DataProvider('answersThatBreakTheContract')]
    public function test_a_source_that_breaks_the_contract_fails_whole(Closure $answer, string $reason, ?string $exception): void
    {
        $this->registerAnswering($answer);

        $result = $this->read()->find('forum.activity');

        $this->assertSame(PeriodTotalsOutcome::Failed, $result?->outcome);
        $this->assertSame([], $result->totals, 'What was right in it is not given either.');
        $this->assertWarnedOnce(array_filter(['type' => 'forum.activity', 'module' => 'forum', 'reason' => $reason, 'exception' => $exception]));
    }

    public function test_two_sources_with_one_type_fail_as_one_and_neither_is_asked(): void
    {
        $first = $this->register('forum', new FakePeriodTotalsSource('forum.activity'));
        $second = $this->register('forum', new FakePeriodTotalsSource('forum.activity'));

        $result = $this->read();

        $this->assertCount(1, $result->sources);
        $this->assertFalse($result->sources[0]->isRead());
        $this->assertSame([], [...$first->asked, ...$second->asked]);
        $this->log->shouldHaveReceived('warning')->twice();
    }

    public function test_a_source_without_a_label_fails_named_by_its_type(): void
    {
        $this->register('forum', new FakePeriodTotalsSource('forum.activity', label: ' '));

        $result = $this->read()->find('forum.activity');

        $this->assertSame(PeriodTotalsOutcome::Failed, $result?->outcome);
        $this->assertSame('forum.activity', $result->label);
        $this->assertWarnedOnce(['type' => 'forum.activity', 'module' => 'forum', 'reason' => 'no_label']);
    }

    /**
     * @return iterable<string, array{string, ?string, array<string, string>}>
     */
    public static function typesOfSomebodyElse(): iterable
    {
        // An invalid type is not repeated in the log: it may be anything
        yield 'invalid' => ['Foro', 'forum', ['module' => 'forum', 'reason' => 'invalid_type']];
        yield 'of another module' => ['surveys.survey', 'forum', ['type' => 'surveys.survey', 'module' => 'forum', 'reason' => 'invalid_type']];
        yield 'of the core' => ['core.thing', 'forum', ['type' => 'core.thing', 'module' => 'forum', 'reason' => 'invalid_type']];
        yield 'of a module named as the core' => ['core.thing', 'core', ['type' => 'core.thing', 'module' => 'core', 'reason' => 'invalid_type']];
    }

    /**
     * @param  array<string, string>  $warning
     */
    #[DataProvider('typesOfSomebodyElse')]
    public function test_a_type_that_is_not_its_owners_leaves_the_owner_unavailable(string $type, string $module, array $warning): void
    {
        $source = $this->register($module, new FakePeriodTotalsSource($type));

        $result = $this->read();

        $this->assertSame([], $result->sources);
        $this->assertSame([$module], $result->unavailableModules);
        $this->assertSame([], $source->asked);
        $this->assertWarnedOnce($warning);
    }

    /** Not even a source of the sibling contract: it gives activities, with accounts in them */
    public function test_a_class_that_is_not_a_source_leaves_its_module_unavailable(): void
    {
        $this->app->bind('forum.source', static fn (): FakePeriodActivitySource => new FakePeriodActivitySource('forum.activity'));
        $this->registry->register('forum.source', 'forum');

        $result = $this->read();

        $this->assertSame(['forum'], $result->unavailableModules);
        $this->assertFalse($result->isComplete());
        // Its type cannot be read: any of that module's is failed, never missing
        $this->assertSame(PeriodTotalsOutcome::Failed, $result->outcomeOf('forum.activity'));
        $this->assertSame(PeriodTotalsOutcome::Missing, $result->outcomeOf('surveys.survey'));
        $this->assertWarnedOnce(['module' => 'forum', 'reason' => 'not_a_source']);
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function brokenMethods(): iterable
    {
        yield 'its type' => ['type', 'unbuildable', ['forum']];
        yield 'its name' => ['label', 'no_label', []];
    }

    /**
     * An Error, as code that calls a method that is not there throws, never leaves the reader
     *
     * @param  list<string>  $unavailable
     */
    #[DataProvider('brokenMethods')]
    public function test_a_source_with_a_broken_method_fails_alone(string $method, string $reason, array $unavailable): void
    {
        $this->register('forum', new class($method) extends FakePeriodTotalsSource
        {
            public function __construct(private readonly string $broken)
            {
                parent::__construct('forum.activity');
            }

            public function type(): string
            {
                return $this->broken === 'type' ? throw new Error('ana@example.test') : parent::type();
            }

            public function label(): string
            {
                return $this->broken === 'label' ? throw new Error('ana@example.test') : parent::label();
            }
        });
        $this->register('surveys', new FakePeriodTotalsSource('surveys.survey'));

        $result = $this->read();

        $this->assertSame($unavailable, $result->unavailableModules);
        $this->assertSame(PeriodTotalsOutcome::Failed, $result->outcomeOf('forum.activity'));
        $this->assertTrue($result->find('surveys.survey')?->isRead());
        $this->assertWarnedOnce(array_filter([
            'type' => $method === 'type' ? null : 'forum.activity',
            'module' => 'forum',
            'reason' => $reason,
            'exception' => Error::class,
        ]));
    }

    public function test_the_name_of_a_source_is_one_short_line_of_plain_text(): void
    {
        $this->register('forum', new FakePeriodTotalsSource('forum.activity', label: "Foro\n\u{202E}".str_repeat('a', 200)));
        $this->register('surveys', new FakePeriodTotalsSource('surveys.survey', label: "\u{200B}"));

        $result = $this->read();

        $this->assertSame('Foro '.str_repeat('a', 114).'…', $result->find('forum.activity')?->label);
        $this->assertSame(PeriodTotalsOutcome::Failed, $result->outcomeOf('surveys.survey'));
    }

    public function test_modules_that_cannot_be_asked_that_are_off_and_that_are_gone_are_told_apart(): void
    {
        $this->registry->markUnreadable('surveys');
        $this->modulesNotRunning = static fn (): ModulesNotRunningDTO => new ModulesNotRunningDTO(['Torneos', 'venue-bookings'], ['forum'], ['Torneos']);

        $result = $this->read();

        $this->assertSame(['forum', 'surveys'], $result->unavailableModules);
        $this->assertSame(['venue-bookings'], $result->inactiveModules);
        $this->assertSame(['Torneos'], $result->uninstalledModules);
        $this->assertFalse($result->isComplete());
        $this->assertSame(PeriodTotalsOutcome::Failed, $result->outcomeOf('forum.activity'));
        $this->assertSame(PeriodTotalsOutcome::Failed, $result->outcomeOf('surveys.survey'));
        $this->assertSame(PeriodTotalsOutcome::Missing, $result->outcomeOf('venue-bookings.booking'));
    }

    public function test_modules_that_are_off_or_gone_do_not_make_the_answer_incomplete(): void
    {
        $this->modulesNotRunning = static fn (): ModulesNotRunningDTO => new ModulesNotRunningDTO(['Torneos', 'venue-bookings'], [], ['Torneos']);

        $this->assertTrue($this->read()->isComplete());
    }

    public function test_while_the_modules_cannot_be_read_no_type_is_missing(): void
    {
        $this->modulesNotRunning = static fn () => throw new Error('ana@example.test');
        $this->register('surveys', new FakePeriodTotalsSource('surveys.survey'));

        $result = $this->read();

        $this->assertTrue($result->modulesUnreadable);
        $this->assertFalse($result->isComplete());
        $this->assertSame(PeriodTotalsOutcome::Read, $result->outcomeOf('surveys.survey'));
        $this->assertSame(PeriodTotalsOutcome::Failed, $result->outcomeOf('forum.activity'));
        $this->assertWarnedOnce(['reason' => 'modules_unreadable', 'exception' => Error::class]);
    }

    public function test_a_failure_is_warned_once_a_day(): void
    {
        $this->register('forum', new FakePeriodTotalsSource('forum.activity', failure: new RuntimeException));

        $this->read();
        $this->read();

        $this->log->shouldHaveReceived('warning')->once();
    }

    public function test_another_failure_of_the_same_source_is_warned_too(): void
    {
        $forum = new class('forum.activity') extends FakePeriodTotalsSource
        {
            public bool $isDown = true;

            public function totals(ActivityPeriod $period): array
            {
                return $this->isDown ? throw new RuntimeException : [...parent::totals($period), ...parent::totals($period)];
            }
        };
        $this->register('forum', $forum);

        $this->read();
        $forum->isDown = false;
        $this->read();

        $this->log->shouldHaveReceived('warning')->twice();
    }

    /** The two period contracts fail alike: each says its own, and neither keeps the other quiet */
    public function test_a_failure_shared_with_the_period_activities_is_warned_by_each(): void
    {
        $modules = Mockery::mock(InactiveModulesInterface::class);
        $modules->shouldReceive('read')->andThrow(new RuntimeException);
        $this->app->instance(InactiveModulesInterface::class, $modules);

        $this->app->make(PeriodActivitiesInterface::class)->activities($this->year());
        $this->app->make(PeriodTotalsInterface::class)->totals($this->year());

        $context = ['reason' => 'modules_unreadable', 'exception' => RuntimeException::class];
        $this->log->shouldHaveReceived('warning')->with('Period activities could not be read from a source', $context)->once();
        $this->log->shouldHaveReceived('warning')->with('Period totals could not be read from a source', $context)->once();
    }

    private function read(): PeriodTotalsResultDTO
    {
        return $this->reader()->totals($this->year());
    }

    private function reader(): PeriodTotalsReader
    {
        $modules = Mockery::mock(InactiveModulesInterface::class);
        $modules->shouldReceive('read')->andReturnUsing($this->modulesNotRunning);

        return new PeriodTotalsReader(
            $this->registry,
            $this->app,
            new DailyWarnings(PeriodTotalsReader::WARNING_PREFIX, fn (): Repository => $this->cache),
            $modules,
        );
    }

    private function year(): ActivityPeriod
    {
        return new ActivityPeriod(new DateTimeImmutable('2026-01-01 00:00'), new DateTimeImmutable('2027-01-01 00:00'));
    }

    private function total(string $key, int $count): PeriodTotalDTO
    {
        return new PeriodTotalDTO($key, 'Total de ejemplo', $count);
    }

    private function register(string $module, FakePeriodTotalsSource $source): FakePeriodTotalsSource
    {
        $id = 'period-totals-source.'.++$this->bindings;
        $this->app->bind($id, static fn (): FakePeriodTotalsSource => $source);
        $this->registry->register($id, $module);

        return $source;
    }

    /**
     * A source of the forum that answers anything, whatever its PHPDoc says
     *
     * @param  Closure(): mixed  $answer
     */
    private function registerAnswering(Closure $answer): void
    {
        $this->app->bind('answering.source', static fn (): PeriodTotalsSourceInterface => new readonly class($answer) implements PeriodTotalsSourceInterface
        {
            /**
             * @param  Closure(): mixed  $answer
             */
            public function __construct(private Closure $answer) {}

            public function type(): string
            {
                return 'forum.activity';
            }

            public function label(): string
            {
                return 'Foro';
            }

            public function totals(ActivityPeriod $period): array
            {
                return ($this->answer)();
            }
        });
        $this->registry->register('answering.source', 'forum');
    }

    /**
     * One warning, with exactly this and the class at fault: never a message, a key or a name
     *
     * @param  array<string, string>  $context
     */
    private function assertWarnedOnce(array $context): void
    {
        $this->log->shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $given) use ($context): bool {
            unset($given['source']);
            $this->assertEquals($context, $given);
            $this->assertSame('Period totals could not be read from a source', $message);

            return true;
        });
    }
}
