<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\PeriodActivities;

use App\Application\Modules\DTOs\ModulesNotRunningDTO;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\PeriodActivities\Contracts\PeriodActivitySourceInterface;
use App\Application\PeriodActivities\DTOs\ActivityAttendanceDTO;
use App\Application\PeriodActivities\DTOs\ActivityCampaignDTO;
use App\Application\PeriodActivities\DTOs\ActivityGameSystemDTO;
use App\Application\PeriodActivities\DTOs\ActivityPeopleDTO;
use App\Application\PeriodActivities\DTOs\ActivityPriceDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivitiesResultDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivitySourceResultDTO;
use App\Application\PeriodActivities\Enums\PeriodActivitiesOutcome;
use App\Application\PeriodActivities\Services\PeriodActivitiesInterface;
use App\Domain\PeriodActivities\AttendanceBasis;
use App\Domain\PeriodActivities\Exceptions\InvalidPeriodActivityException;
use App\Domain\PeriodActivities\PeriodActivityAccess;
use App\Domain\PeriodActivities\PeriodActivityKind;
use App\Domain\PeriodActivities\PeriodActivityRule;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use App\Infrastructure\PeriodActivities\PeriodActivitiesReader;
use App\Infrastructure\PeriodActivities\PeriodActivitySourceRegistry;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Support\DailyWarnings;
use Closure;
use DateTimeImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Tests\Support\PeriodActivities\FakePeriodActivitySource;
use Tests\TestCase;

final class PeriodActivitiesReaderTest extends TestCase
{
    use LazilyRefreshDatabase;

    private PeriodActivitySourceRegistry $registry;

    private Repository $cache;

    /** @var Closure(): ModulesNotRunningDTO What the installed modules answer when the reader asks about them */
    private Closure $modulesNotRunning;

    private int $bindings = 0;

    /** Set by the tests that check what is logged */
    private MockInterface $log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = new PeriodActivitySourceRegistry;
        $this->cache = new Repository(new ArrayStore);
        $this->modulesNotRunning = static fn (): ModulesNotRunningDTO => new ModulesNotRunningDTO([], []);
    }

    public function test_the_reader_is_bound_once_per_request_or_job(): void
    {
        $reader = $this->app->make(PeriodActivitiesInterface::class);

        $this->assertSame($reader, $this->app->make(PeriodActivitiesInterface::class));
        $this->app->forgetScopedInstances();
        $this->assertNotSame($reader, $this->app->make(PeriodActivitiesInterface::class));
    }

    public function test_without_sources_the_answer_is_complete_and_every_type_is_missing(): void
    {
        $result = $this->read();

        $this->assertSame([], $result->sources);
        $this->assertSame([], $result->unavailableModules);
        $this->assertTrue($result->isComplete());
        $this->assertNull($result->find('game-tables.table'));
        $this->assertSame(PeriodActivitiesOutcome::Missing, $result->outcomeOf('game-tables.table'));
    }

    public function test_each_source_answers_apart_sorted_by_type(): void
    {
        $this->register('tournaments', new FakePeriodActivitySource('tournaments.tournament', [$this->activity('t-1')], label: 'Torneos'));
        $this->register('game-tables', new FakePeriodActivitySource('game-tables.table', label: 'Partidas'));

        $result = $this->read();

        $this->assertSame(
            [['game-tables.table', 'Partidas', []], ['tournaments.tournament', 'Torneos', ['t-1']]],
            array_map(fn (PeriodActivitySourceResultDTO $source): array => [$source->type, $source->label, $this->ids($source)], $result->sources),
        );
        $this->assertTrue($result->isComplete());
        $this->assertSame(PeriodActivitiesOutcome::Read, $result->outcomeOf('game-tables.table'));
    }

    public function test_a_source_is_asked_for_the_period_given(): void
    {
        $source = $this->register('game-tables', new FakePeriodActivitySource('game-tables.table'));
        $period = $this->year();

        $this->reader()->activities($period);

        $this->assertSame([$period], $source->asked);
    }

    public function test_a_source_that_throws_fails_alone_without_its_message(): void
    {
        $this->log = Log::spy();
        $this->register('game-tables', new FakePeriodActivitySource('game-tables.table', failure: new RuntimeException('ana@example.test'), label: 'Partidas'));
        $this->register('tournaments', new FakePeriodActivitySource('tournaments.tournament', [$this->activity('t-1')]));

        $result = $this->read();

        $failed = $result->find('game-tables.table');
        $this->assertSame(PeriodActivitiesOutcome::Failed, $failed?->outcome);
        $this->assertSame('Partidas', $failed->label);
        $this->assertSame([], $failed->activities);
        $this->assertTrue($result->find('tournaments.tournament')?->isRead());
        $this->assertFalse($result->isComplete());
        $this->assertWarned('threw', [
            'type' => 'game-tables.table',
            'module' => 'game-tables',
            'exception' => RuntimeException::class,
        ]);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function repeatedIds(): iterable
    {
        yield 'the same id' => [['t-1', 't-1']];
        yield 'a UUID in capitals' => [['01a24f6f-e672-7824-b992-333342ea5d39', '01A24F6F-E672-7824-B992-333342EA5D39']];
    }

    /**
     * @param  list<string>  $ids
     */
    #[DataProvider('repeatedIds')]
    public function test_a_source_that_repeats_an_id_fails(array $ids): void
    {
        $this->log = Log::spy();
        $this->register('tournaments', new FakePeriodActivitySource('tournaments.tournament', array_map($this->activity(...), $ids)));

        $this->assertSame(PeriodActivitiesOutcome::Failed, $this->read()->outcomeOf('tournaments.tournament'));
        $this->assertWarned('repeated_id', ['activity' => strtolower($ids[0])]);
    }

    public function test_the_same_id_in_two_sources_is_two_activities(): void
    {
        $this->register('tournaments', new FakePeriodActivitySource('tournaments.tournament', [$this->activity('1')]));
        $this->register('game-tables', new FakePeriodActivitySource('game-tables.table', [$this->activity('1')]));

        $this->assertTrue($this->read()->isComplete());
    }

    public function test_a_source_that_answers_something_outside_the_period_fails(): void
    {
        $this->log = Log::spy();
        $late = $this->activity('t-1', new DateTimeImmutable('2027-01-01 00:00'));
        $this->registerAnswering('tournaments', 'tournaments.tournament', [$late]);

        $this->assertSame(PeriodActivitiesOutcome::Failed, $this->read()->outcomeOf('tournaments.tournament'));
        $this->assertWarned('outside_period', ['activity' => 't-1']);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function answersThatBreakTheContract(): iterable
    {
        yield 'something else in the list' => [[new stdClass]];
        yield 'a map' => [['t-1' => self::activity('t-1')]];
    }

    #[DataProvider('answersThatBreakTheContract')]
    public function test_a_source_that_breaks_the_contract_fails(mixed $answer): void
    {
        $this->log = Log::spy();
        $this->registerAnswering('tournaments', 'tournaments.tournament', $answer);

        $this->assertSame(PeriodActivitiesOutcome::Failed, $this->read()->outcomeOf('tournaments.tournament'));
        $this->assertWarned('broke_contract');
    }

    public function test_two_sources_with_one_type_fail_as_one(): void
    {
        $this->log = Log::spy();
        $first = $this->register('game-tables', new FakePeriodActivitySource('game-tables.table', [$this->activity('1')]));
        $second = $this->register('game-tables', new FakePeriodActivitySource('game-tables.table', [$this->activity('2')]));

        $result = $this->read();

        $this->assertCount(1, $result->sources);
        $this->assertFalse($result->sources[0]->isRead());
        $this->assertSame([], [...$first->asked, ...$second->asked], 'Neither is asked: which one is right is not known.');
        $this->assertWarned('duplicate_type');
    }

    public function test_a_source_without_a_label_fails_named_by_its_type(): void
    {
        $this->log = Log::spy();
        $this->register('game-tables', new FakePeriodActivitySource('game-tables.table', label: ' '));

        $result = $this->read()->find('game-tables.table');

        $this->assertSame(PeriodActivitiesOutcome::Failed, $result?->outcome);
        $this->assertSame('game-tables.table', $result->label);
        $this->assertWarned('no_label');
    }

    /** Unlike the period totals, which keep it on one short line: this contract has always given it as it is */
    public function test_the_label_of_a_source_is_only_trimmed(): void
    {
        $label = "Partidas\nde\u{200B}  mesa ".str_repeat('a', 200);
        $this->register('game-tables', new FakePeriodActivitySource('game-tables.table', label: "  {$label}\n"));

        $this->assertSame($label, $this->read()->find('game-tables.table')?->label);
    }

    public function test_a_source_that_cannot_be_built_leaves_its_module_unavailable(): void
    {
        $this->log = Log::spy();
        $this->app->bind('broken.source', static fn () => throw new RuntimeException('ana@example.test'));
        $this->registry->register('broken.source', 'game-tables');
        $this->register('tournaments', new FakePeriodActivitySource('tournaments.tournament'));

        $result = $this->read();

        $this->assertSame(['game-tables'], $result->unavailableModules);
        $this->assertFalse($result->isComplete());
        // Its type cannot be read: any of that module's is failed, never missing
        $this->assertSame(PeriodActivitiesOutcome::Failed, $result->outcomeOf('game-tables.table'));
        $this->assertSame(PeriodActivitiesOutcome::Read, $result->outcomeOf('tournaments.tournament'));
        $this->assertSame(PeriodActivitiesOutcome::Missing, $result->outcomeOf('venue-bookings.workshop'));
        $this->assertWarned('unbuildable', ['source' => 'broken.source', 'module' => 'game-tables', 'exception' => RuntimeException::class]);
    }

    public function test_a_class_that_is_not_a_source_leaves_its_owner_unavailable(): void
    {
        $this->log = Log::spy();
        $this->app->bind('core.source', static fn (): stdClass => new stdClass);
        $this->registry->register('core.source');

        $this->assertSame(['core'], $this->read()->unavailableModules);
        $this->assertWarned('not_a_source', ['module' => 'core']);
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function typesOfSomebodyElse(): iterable
    {
        yield 'invalid' => ['Partidas', 'game-tables'];
        yield 'of another module' => ['tournaments.tournament', 'game-tables'];
        yield 'of the core' => ['core.event', 'game-tables'];
        yield 'of a module named as the core' => ['core.event', 'core'];
        yield 'of a module, in the core' => ['game-tables.table', null];
    }

    #[DataProvider('typesOfSomebodyElse')]
    public function test_a_type_that_is_not_its_owners_leaves_the_owner_unavailable(string $type, ?string $module): void
    {
        $this->log = Log::spy();
        $source = $this->register($module, new FakePeriodActivitySource($type));

        $result = $this->read();

        $this->assertSame([], $result->sources);
        $this->assertSame([$module ?? 'core'], $result->unavailableModules);
        $this->assertSame([], $source->asked);
        $this->assertWarned('invalid_type');
    }

    public function test_a_module_whose_hook_threw_is_unavailable(): void
    {
        $this->log = Log::spy();
        $this->registry->markUnreadable('game-tables');

        $result = $this->read();

        $this->assertSame(['game-tables'], $result->unavailableModules);
        $this->assertSame(PeriodActivitiesOutcome::Failed, $result->outcomeOf('game-tables.table'));
        $this->assertWarned('unreadable_hook', ['module' => 'game-tables']);
    }

    /** Enabled and compatible, but not loaded: its sources never registered, and nobody can tell which it had */
    public function test_a_broken_module_is_unavailable_and_an_inactive_one_is_missing(): void
    {
        $this->log = Log::spy();
        $this->modulesNotRunning = static fn (): ModulesNotRunningDTO => new ModulesNotRunningDTO(inactive: ['venue-bookings'], broken: ['game-tables']);
        $this->register('tournaments', new FakePeriodActivitySource('tournaments.tournament'));

        $result = $this->read();

        $this->assertSame(['game-tables'], $result->unavailableModules);
        $this->assertFalse($result->isComplete());
        $this->assertSame(PeriodActivitiesOutcome::Failed, $result->outcomeOf('game-tables.table'));
        $this->assertSame(PeriodActivitiesOutcome::Read, $result->outcomeOf('tournaments.tournament'));
        $this->assertSame(PeriodActivitiesOutcome::Missing, $result->outcomeOf('venue-bookings.workshop'));
        $this->assertSame(['venue-bookings'], $result->inactiveModules);
        $this->assertWarned('module_not_loaded', ['module' => 'game-tables']);
    }

    /** Turned off or refused, not failing: the answer is whole for what runs, and says what does not */
    public function test_inactive_modules_are_named_without_making_the_answer_incomplete(): void
    {
        $this->modulesNotRunning = static fn (): ModulesNotRunningDTO => new ModulesNotRunningDTO(['tournaments', 'venue-bookings'], []);

        $result = $this->read();

        $this->assertSame(['tournaments', 'venue-bookings'], $result->inactiveModules);
        $this->assertTrue($result->isComplete());
    }

    /** Its hook is read before the module boots, so one that broke later may still answer */
    public function test_a_source_a_broken_module_did_register_still_answers(): void
    {
        $this->modulesNotRunning = static fn (): ModulesNotRunningDTO => new ModulesNotRunningDTO([], ['game-tables']);
        $this->register('game-tables', new FakePeriodActivitySource('game-tables.table', [$this->activity('1')]));

        $result = $this->read();

        $this->assertSame(PeriodActivitiesOutcome::Read, $result->outcomeOf('game-tables.table'));
        $this->assertSame(PeriodActivitiesOutcome::Failed, $result->outcomeOf('game-tables.campaign_session'));
        $this->assertFalse($result->isComplete());
    }

    public function test_while_the_modules_cannot_be_read_no_type_is_missing(): void
    {
        $this->log = Log::spy();
        $this->modulesNotRunning = static fn () => throw new RuntimeException('ana@example.test');
        $this->register('tournaments', new FakePeriodActivitySource('tournaments.tournament'));

        $result = $this->read();

        $this->assertTrue($result->modulesUnreadable);
        $this->assertSame([], $result->unavailableModules);
        $this->assertFalse($result->isComplete());
        $this->assertSame(PeriodActivitiesOutcome::Read, $result->outcomeOf('tournaments.tournament'));
        $this->assertSame(PeriodActivitiesOutcome::Failed, $result->outcomeOf('game-tables.table'));
        $this->assertWarned('modules_unreadable', ['exception' => RuntimeException::class]);
    }

    public function test_anonymized_and_deleted_accounts_become_unidentified_people_and_deactivated_ones_stay(): void
    {
        [$active, $anonymized, $deactivated] = $this->accounts(3);
        $this->anonymize($anonymized);
        UserModel::query()->whereKey($deactivated)->firstOrFail()->delete();
        $deleted = (string) Str::uuid7();
        $people = new ActivityPeopleDTO([$active, $anonymized, $deactivated, $deleted], guests: 4, unidentified: 1);
        $this->register('game-tables', new FakePeriodActivitySource('game-tables.table', [
            $this->activity('1', attendance: ActivityAttendanceDTO::actual($people), volunteers: $people),
        ]));

        $activity = $this->read()->sources[0]->activities[0];

        foreach ([$activity->attendance->people, $activity->volunteers] as $read) {
            $this->assertSame([$active, $deactivated], $read?->userIds);
            $this->assertSame(4, $read->guests);
            $this->assertSame(3, $read->unidentified);
            $this->assertSame($people->count(), $read->count(), 'Nobody who took part leaves the figure.');
        }
        $this->assertSame(AttendanceBasis::Actual, $activity->attendance->basis);
    }

    public function test_bots_are_not_people(): void
    {
        [$ana, $bot] = $this->accounts(2);
        DB::table('users')->where('id', $bot)->update(['bot_key' => 'example.helper']);
        $this->register('game-tables', new FakePeriodActivitySource('game-tables.table', [
            $this->activity('1', attendance: ActivityAttendanceDTO::confirmedRegistrations(new ActivityPeopleDTO([$ana, $bot]))),
        ]));

        $people = $this->read()->sources[0]->activities[0]->attendance->people;

        $this->assertSame([$ana], $people?->userIds);
        $this->assertSame(1, $people->count());
    }

    public function test_an_activity_keeps_everything_else_when_an_account_leaves_it(): void
    {
        [$anonymized] = $this->accounts(1);
        $this->anonymize($anonymized);
        $given = new PeriodActivityDTO(
            id: '1',
            kind: PeriodActivityKind::CampaignSession,
            title: 'Sesión 3',
            startsAt: new DateTimeImmutable('2026-03-14 17:00'),
            endsAt: new DateTimeImmutable('2026-03-14 21:00'),
            attendance: ActivityAttendanceDTO::confirmedRegistrations(new ActivityPeopleDTO([$anonymized])),
            volunteers: null,
            place: 'Local social',
            eventId: (string) Str::uuid7(),
            campaign: new ActivityCampaignDTO('c-1', 'La Marca del Este'),
            gameSystem: new ActivityGameSystemDTO('pf2', 'Pathfinder 2'),
            price: new ActivityPriceDTO(0, 300),
            access: PeriodActivityAccess::InviteOnly,
        );
        $this->register('game-tables', new FakePeriodActivitySource('game-tables.table', [$given]));

        $read = $this->read()->sources[0]->activities[0];

        $this->assertEquals(ActivityAttendanceDTO::confirmedRegistrations(new ActivityPeopleDTO(unidentified: 1)), $read->attendance);
        $this->assertEquals($given, $read->withPeople($given->attendance, $given->volunteers));
    }

    public function test_unknown_people_stay_unknown(): void
    {
        $this->register('game-tables', new FakePeriodActivitySource('game-tables.table', [$this->activity('1')]));

        $activity = $this->read()->sources[0]->activities[0];

        $this->assertFalse($activity->attendance->isKnown());
        $this->assertNull($activity->attendance->people);
        $this->assertNull($activity->volunteers);
    }

    public function test_accounts_are_checked_in_batches(): void
    {
        $ids = $this->accounts(6);
        $activities = [];
        foreach ($ids as $position => $id) {
            $activities[] = $this->activity((string) $position, attendance: ActivityAttendanceDTO::actual(new ActivityPeopleDTO([$id])));
        }
        $this->register('game-tables', new FakePeriodActivitySource('game-tables.table', $activities));

        DB::enableQueryLog();
        $this->read();

        $this->assertCount(1, DB::getQueryLog());
    }

    public function test_a_source_fails_when_its_accounts_cannot_be_checked_and_one_without_accounts_does_not(): void
    {
        $this->log = Log::spy();
        $withAccounts = $this->activity('1', attendance: ActivityAttendanceDTO::actual(new ActivityPeopleDTO([(string) Str::uuid7()])));
        $this->register('game-tables', new FakePeriodActivitySource('game-tables.table', [$withAccounts]));
        $this->register('tournaments', new FakePeriodActivitySource('tournaments.tournament', [$this->activity('t-1')]));
        DB::listen(static function (): void {
            throw new RuntimeException('The database is gone.');
        });

        $result = $this->read();

        $this->assertSame(PeriodActivitiesOutcome::Failed, $result->outcomeOf('game-tables.table'));
        $this->assertSame(PeriodActivitiesOutcome::Read, $result->outcomeOf('tournaments.tournament'));
        $this->assertWarned('accounts_unreadable');
    }

    public function test_an_activity_that_breaks_a_rule_is_named_with_the_rule(): void
    {
        $this->log = Log::spy();
        $this->registerBuilding(static fn (): PeriodActivityDTO => PeriodActivityDTO::locate('t-7', static fn (): PeriodActivityDTO => throw InvalidPeriodActivityException::breaking(PeriodActivityRule::NegativePrice)));

        $this->assertSame(PeriodActivitiesOutcome::Failed, $this->read()->outcomeOf('tournaments.tournament'));
        $this->assertWarned('broke_contract', ['activity' => 't-7', 'rule' => 'negative_price', 'exception' => InvalidPeriodActivityException::class]);
    }

    public function test_an_activity_that_cannot_be_built_is_named_with_what_failed(): void
    {
        $this->log = Log::spy();
        $this->registerBuilding(static fn (): PeriodActivityDTO => PeriodActivityDTO::locate('t-7', static fn (): PeriodActivityDTO => throw new RuntimeException('ana@example.test')));

        $this->read();

        $this->assertWarned('threw', ['activity' => 't-7', 'exception' => RuntimeException::class]);
    }

    /** Once the first row is mended, the next one is told the same day */
    public function test_each_broken_activity_is_warned_on_its_own(): void
    {
        $this->log = Log::spy();
        $broken = 't-1';
        $this->registerBuilding(static function () use (&$broken): PeriodActivityDTO {
            return PeriodActivityDTO::locate($broken, static fn (): PeriodActivityDTO => throw InvalidPeriodActivityException::breaking(PeriodActivityRule::BlankTitle));
        });

        $this->read();
        $this->read();
        $broken = 't-2';
        $this->read();

        $this->log->shouldHaveReceived('warning')->twice();
        $this->assertWarned('broke_contract', ['activity' => 't-1']);
        $this->assertWarned('broke_contract', ['activity' => 't-2']);
    }

    public function test_a_source_whose_label_throws_fails_named_by_its_type(): void
    {
        $this->log = Log::spy();
        $this->register('game-tables', new class('game-tables.table') extends FakePeriodActivitySource
        {
            public function label(): string
            {
                throw new RuntimeException('ana@example.test');
            }
        });
        $this->register('tournaments', new FakePeriodActivitySource('tournaments.tournament'));

        $result = $this->read();

        $this->assertSame('game-tables.table', $result->find('game-tables.table')?->label);
        $this->assertSame(PeriodActivitiesOutcome::Failed, $result->outcomeOf('game-tables.table'));
        $this->assertSame(PeriodActivitiesOutcome::Read, $result->outcomeOf('tournaments.tournament'));
        $this->assertWarned('no_label', ['exception' => RuntimeException::class]);
    }

    public function test_a_source_whose_type_throws_leaves_its_module_unavailable(): void
    {
        $this->log = Log::spy();
        $this->register('game-tables', new class extends FakePeriodActivitySource
        {
            public function type(): string
            {
                throw new RuntimeException('ana@example.test');
            }
        });
        $this->register('tournaments', new FakePeriodActivitySource('tournaments.tournament'));

        $result = $this->read();

        $this->assertSame(['game-tables'], $result->unavailableModules);
        $this->assertSame(PeriodActivitiesOutcome::Read, $result->outcomeOf('tournaments.tournament'));
        $this->assertWarned('unbuildable', ['module' => 'game-tables', 'exception' => RuntimeException::class]);
    }

    /** An event with unknown attendance and known volunteers: their ids are checked all the same */
    public function test_volunteers_are_checked_when_the_attendance_is_unknown(): void
    {
        [$ana, $anonymized] = $this->accounts(2);
        $this->anonymize($anonymized);
        $this->register('game-tables', new FakePeriodActivitySource('game-tables.table', [
            $this->activity('1', volunteers: new ActivityPeopleDTO([$ana, $anonymized])),
        ]));

        $activity = $this->read()->sources[0]->activities[0];

        $this->assertFalse($activity->attendance->isKnown());
        $this->assertSame([$ana], $activity->volunteers?->userIds);
        $this->assertSame(1, $activity->volunteers->unidentified);
    }

    /** The one its type belongs to answers; the other owner is told apart, never silently replaced */
    public function test_a_class_registered_by_two_owners_counts_for_the_one_its_type_names(): void
    {
        $source = new FakePeriodActivitySource('game-tables.table', [$this->activity('1')]);
        $this->app->bind('shared.source', static fn (): FakePeriodActivitySource => $source);
        $this->registry->register('shared.source', 'game-tables');
        $this->registry->register('shared.source', 'tournaments');

        $result = $this->read();

        $this->assertCount(1, $result->sources);
        $this->assertSame(PeriodActivitiesOutcome::Read, $result->outcomeOf('game-tables.table'));
        $this->assertSame(['tournaments'], $result->unavailableModules);
    }

    public function test_a_failure_is_warned_once_a_day(): void
    {
        $this->log = Log::spy();
        $this->register('game-tables', new FakePeriodActivitySource('game-tables.table', failure: new RuntimeException));

        $this->read();
        $this->read();

        $this->log->shouldHaveReceived('warning')->once();
    }

    private function read(): PeriodActivitiesResultDTO
    {
        return $this->reader()->activities($this->year());
    }

    private function reader(): PeriodActivitiesReader
    {
        return new PeriodActivitiesReader(
            $this->registry,
            $this->app,
            new DailyWarnings(PeriodActivitiesReader::WARNING_PREFIX, fn (): Repository => $this->cache),
            new readonly class($this->modulesNotRunning) implements InactiveModulesInterface
            {
                /**
                 * @param  Closure(): ModulesNotRunningDTO  $answer
                 */
                public function __construct(private Closure $answer) {}

                public function read(): ModulesNotRunningDTO
                {
                    return ($this->answer)();
                }

                public function names(): array
                {
                    return $this->read()->inactive;
                }
            },
        );
    }

    private function year(): ActivityPeriod
    {
        return new ActivityPeriod(new DateTimeImmutable('2026-01-01 00:00'), new DateTimeImmutable('2027-01-01 00:00'));
    }

    private function register(?string $module, FakePeriodActivitySource $source): FakePeriodActivitySource
    {
        $id = 'period-activity-source.'.++$this->bindings;
        $this->app->bind($id, static fn (): FakePeriodActivitySource => $source);
        $this->registry->register($id, $module);

        return $source;
    }

    /**
     * A tournaments source with one activity, built when it is asked
     *
     * @param  Closure(): PeriodActivityDTO  $build
     */
    private function registerBuilding(Closure $build): void
    {
        $this->app->bind('building.source', static fn (): PeriodActivitySourceInterface => new readonly class($build) implements PeriodActivitySourceInterface
        {
            /**
             * @param  Closure(): PeriodActivityDTO  $build
             */
            public function __construct(private Closure $build) {}

            public function type(): string
            {
                return 'tournaments.tournament';
            }

            public function label(): string
            {
                return 'Torneos';
            }

            public function activities(ActivityPeriod $period): array
            {
                return [($this->build)()];
            }
        });
        $this->registry->register('building.source', 'tournaments');
    }

    /** A source that answers anything, whatever its PHPDoc says and whatever the period */
    private function registerAnswering(string $module, string $type, mixed $answer): void
    {
        $id = 'period-activity-source.'.++$this->bindings;
        $this->app->bind($id, static fn (): PeriodActivitySourceInterface => new readonly class($type, $answer) implements PeriodActivitySourceInterface
        {
            public function __construct(private string $type, private mixed $answer) {}

            public function type(): string
            {
                return $this->type;
            }

            public function label(): string
            {
                return 'Cosas de ejemplo';
            }

            public function activities(ActivityPeriod $period): array
            {
                return $this->answer;
            }
        });
        $this->registry->register($id, $module);
    }

    private static function activity(
        string $id,
        ?DateTimeImmutable $startsAt = null,
        ?ActivityAttendanceDTO $attendance = null,
        ?ActivityPeopleDTO $volunteers = null,
    ): PeriodActivityDTO {
        $startsAt ??= new DateTimeImmutable('2026-03-14 17:00');

        return new PeriodActivityDTO(
            id: $id,
            kind: PeriodActivityKind::GameSession,
            title: 'Partida '.$id,
            startsAt: $startsAt,
            endsAt: $startsAt->modify('+4 hours'),
            attendance: $attendance ?? ActivityAttendanceDTO::unknown(),
            volunteers: $volunteers,
        );
    }

    /**
     * @return list<string>
     */
    private function ids(PeriodActivitySourceResultDTO $source): array
    {
        return array_map(static fn (PeriodActivityDTO $activity): string => $activity->id, $source->activities);
    }

    /**
     * @return list<string>
     */
    private function accounts(int $count): array
    {
        return array_values(UserModel::factory()->count($count)->create()->map(static fn (UserModel $user): string => (string) $user->id)->all());
    }

    private function anonymize(string $userId): void
    {
        UserModel::query()->whereKey($userId)->update(['anonymized_at' => now()]);
    }

    /**
     * @param  array<string, string>  $context
     */
    private function assertWarned(string $reason, array $context = []): void
    {
        $this->log->shouldHaveReceived('warning')->withArgs(function (string $message, array $given) use ($reason, $context): bool {
            // Class, type, module, reason, exception class, and the activity and rule at fault: never a message or a title
            $this->assertSame([], array_diff(array_keys($given), ['source', 'type', 'module', 'reason', 'exception', 'activity', 'rule']));
            $this->assertStringNotContainsString('ana@example.test', $message.json_encode($given));

            return ($given['reason'] ?? null) === $reason && array_intersect_assoc($context, $given) === $context;
        });
    }
}
