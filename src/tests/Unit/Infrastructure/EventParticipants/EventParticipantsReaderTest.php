<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\EventParticipants;

use App\Application\EventParticipants\Contracts\EventParticipantSourceInterface;
use App\Application\EventParticipants\DTOs\ErasedEventGuestDTO;
use App\Application\EventParticipants\DTOs\EventGuestDTO;
use App\Application\EventParticipants\DTOs\EventParticipantsDTO;
use App\Application\EventParticipants\Enums\EventParticipantsOutcome;
use App\Application\EventParticipants\Services\ErasedEventGuestsInterface;
use App\Application\EventParticipants\Services\EventParticipantsInterface;
use App\Application\Modules\DTOs\ModulesNotRunningDTO;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Infrastructure\EventParticipants\EventParticipantSourceRegistry;
use App\Infrastructure\EventParticipants\EventParticipantsReader;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Support\DailyWarnings;
use Closure;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;
use Tests\Support\EventParticipants\FakeEventParticipantSource;
use Tests\Support\EventParticipants\SecondFakeEventParticipantSource;
use Tests\TestCase;

final class EventParticipantsReaderTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string EVENT = '01a24f6f-e672-7824-b992-333342ea5d39';

    private EventParticipantSourceRegistry $registry;

    /** Classes the sources of a test are bound to, in the order the registry lists them */
    private const array SOURCE_CLASSES = [FakeEventParticipantSource::class, SecondFakeEventParticipantSource::class];

    private int $bindings = 0;

    /** @var Closure(): ModulesNotRunningDTO What the reader is told about the modules not running */
    private Closure $modulesNotRunning;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = new EventParticipantSourceRegistry;
        $this->modulesNotRunning = static fn (): ModulesNotRunningDTO => new ModulesNotRunningDTO([], []);
    }

    public function test_the_reader_is_bound_once_per_request_or_job(): void
    {
        $reader = $this->app->make(EventParticipantsInterface::class);

        $this->assertSame($reader, $this->app->make(EventParticipantsInterface::class));
        $this->app->forgetScopedInstances();
        $this->assertNotSame($reader, $this->app->make(EventParticipantsInterface::class));
    }

    public function test_without_sources_an_event_is_read_with_nobody(): void
    {
        $result = $this->reader()->participantsOf(self::EVENT);

        $this->assertSame(EventParticipantsOutcome::Read, $result->outcome);
        $this->assertSame(0, $result->count());
    }

    public function test_accounts_of_every_source_are_joined_once_in_the_order_they_came(): void
    {
        [$ana, $luis, $eva] = $this->accounts(3);
        $this->register('event-registrations', new EventParticipantsDTO([$ana, $luis]));
        $this->register('game-tables', new EventParticipantsDTO([$eva, $ana]));

        $result = $this->reader()->participantsOf(self::EVENT);

        $this->assertTrue($result->isRead());
        $this->assertSame([$ana, $luis, $eva], $result->userIds);
    }

    public function test_sources_are_asked_with_the_event_id_in_lower_case(): void
    {
        $source = $this->register('game-tables', new EventParticipantsDTO);

        $this->reader()->participantsOf(strtoupper(self::EVENT));

        $this->assertSame([self::EVENT], $source->asked);
    }

    public function test_an_id_that_cannot_be_an_event_has_nobody_and_no_source_is_asked(): void
    {
        $source = $this->register('game-tables', new EventParticipantsDTO);

        $result = $this->reader()->participantsOf('rol-navideno');

        $this->assertTrue($result->isRead());
        $this->assertSame(0, $result->count());
        $this->assertSame([], $source->asked);
    }

    public function test_an_account_given_in_capitals_counts_once(): void
    {
        [$ana] = $this->accounts(1);
        $this->register('event-registrations', new EventParticipantsDTO([strtoupper($ana)]));
        $this->register('game-tables', new EventParticipantsDTO([$ana]));

        $this->assertSame([$ana], $this->reader()->participantsOf(self::EVENT)->userIds);
    }

    public function test_anonymized_deactivated_unknown_and_bot_accounts_are_left_out(): void
    {
        [$active, $anonymized, $deactivated, $bot] = $this->accounts(4);
        UserModel::query()->whereKey($anonymized)->update(['anonymized_at' => now()]);
        UserModel::query()->whereKey($deactivated)->firstOrFail()->delete();
        DB::table('users')->where('id', $bot)->update(['bot_key' => 'example.helper']);
        $unknown = (string) Str::uuid7();

        $this->register('game-tables', new EventParticipantsDTO([$anonymized, $active, $deactivated, $bot, $unknown]));

        $this->assertSame([$active], $this->reader()->participantsOf(self::EVENT)->userIds);
    }

    public function test_whoever_can_no_longer_be_reached_still_counts_in_the_total(): void
    {
        [$active, $anonymized, $deactivated] = $this->accounts(3);
        $gone = (string) Str::uuid7();
        $this->register('game-tables', new EventParticipantsDTO([$active, $anonymized, $deactivated, $gone]));
        $before = $this->reader()->participantsOf(self::EVENT);

        UserModel::query()->whereKey($anonymized)->update(['anonymized_at' => now()]);
        UserModel::query()->whereKey($deactivated)->firstOrFail()->delete();
        $after = $this->reader()->participantsOf(self::EVENT);

        $this->assertSame([3, 1, 4], [$before->count(), $before->unidentified, $before->totalCount()]);
        $this->assertSame([1, 3, 4], [$after->count(), $after->unidentified, $after->totalCount()]);
    }

    public function test_an_account_nobody_can_reach_counts_once_whatever_the_sources_naming_it(): void
    {
        [$anonymized] = $this->accounts(1);
        UserModel::query()->whereKey($anonymized)->update(['anonymized_at' => now()]);
        $this->register('event-registrations', new EventParticipantsDTO([$anonymized]));
        $this->register('game-tables', new EventParticipantsDTO([strtoupper($anonymized)]));

        $this->assertSame(1, $this->reader()->participantsOf(self::EVENT)->totalCount());
    }

    public function test_a_bot_never_counts_not_even_a_deactivated_one(): void
    {
        [$bot, $retired] = $this->accounts(2);
        DB::table('users')->where('id', $bot)->update(['bot_key' => 'example.helper']);
        DB::table('users')->where('id', $retired)->update(['bot_key' => 'example.retired', 'deleted_at' => now()]);
        $this->register('game-tables', new EventParticipantsDTO([$bot, $retired]));

        $this->assertSame(0, $this->reader()->participantsOf(self::EVENT)->totalCount());
    }

    public function test_guests_whose_data_a_source_erased_add_up(): void
    {
        [$ana] = $this->accounts(1);
        $this->register('tournaments', new EventParticipantsDTO([$ana], unidentified: 2));
        $this->register('game-tables', new EventParticipantsDTO(guests: [new EventGuestDTO('8', 'Luis', 'luis@example.test')], unidentified: 1));

        $result = $this->reader()->participantsOf(self::EVENT);

        $this->assertSame([2, 3, 5], [$result->count(), $result->unidentified, $result->totalCount()]);
    }

    public function test_a_guest_with_the_address_of_a_deactivated_account_is_one_person(): void
    {
        [$ana] = $this->accounts(1);
        $account = UserModel::query()->whereKey($ana)->firstOrFail();
        $account->delete();
        $this->register('event-registrations', new EventParticipantsDTO([$ana]));
        $this->register('game-tables', new EventParticipantsDTO(guests: [new EventGuestDTO('7', 'Ana', strtoupper($account->email))]));

        $result = $this->reader()->participantsOf(self::EVENT);

        $this->assertCount(1, $result->guests);
        $this->assertSame([0, 1], [$result->unidentified, $result->totalCount()]);
    }

    public function test_guests_are_kept_once_by_email_whatever_its_capitals_with_the_module_in_their_reference(): void
    {
        $this->register('game-tables', new EventParticipantsDTO(guests: [
            new EventGuestDTO('7', 'Ana', 'Ana@Example.test'),
            new EventGuestDTO('8', 'Ana otra vez', 'ana@example.test'),
        ]));
        $this->register(null, new EventParticipantsDTO(guests: [
            new EventGuestDTO('7', 'Luis', 'luis@example.test'),
            new EventGuestDTO('9', 'Ana', 'ANA@EXAMPLE.TEST'),
        ]));

        $guests = $this->reader()->participantsOf(self::EVENT)->guests;

        $this->assertSame(
            [['game-tables:7', 'Ana', 'Ana@Example.test'], ['core:7', 'Luis', 'luis@example.test']],
            array_map(static fn (EventGuestDTO $guest): array => [$guest->reference, $guest->displayName, $guest->email], $guests),
        );
    }

    public function test_a_source_that_throws_fails_the_whole_read_without_its_message(): void
    {
        [$ana] = $this->accounts(1);
        $this->register('event-registrations', new EventParticipantsDTO([$ana]));
        $this->bindSource('game-tables', static fn (): EventParticipantSourceInterface => new class extends FakeEventParticipantSource
        {
            public function participantsOf(string $eventId): EventParticipantsDTO
            {
                throw new RuntimeException('secret@example.test');
            }
        });
        $log = Log::spy();

        $result = $this->reader()->participantsOf(self::EVENT);

        $this->assertSame(EventParticipantsOutcome::Failed, $result->outcome);
        $this->assertSame(0, $result->totalCount());
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['module'] === 'game-tables'
                && $context['reason'] === 'threw'
                && $context['exception'] === RuntimeException::class
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'secret@example.test'),
        );
    }

    public function test_a_source_breaking_the_contract_fails_the_read(): void
    {
        $this->bindSource('game-tables', static fn (): EventParticipantSourceInterface => new class extends FakeEventParticipantSource
        {
            public function participantsOf(string $eventId): EventParticipantsDTO
            {
                return new EventParticipantsDTO(['not-a-uuid']);
            }
        });

        $this->assertSame(EventParticipantsOutcome::Failed, $this->reader()->participantsOf(self::EVENT)->outcome);
    }

    public function test_a_registered_class_that_is_not_a_source_fails_the_read(): void
    {
        $this->bindSource('game-tables', static fn (): stdClass => new stdClass);
        $log = Log::spy();

        $this->assertSame(EventParticipantsOutcome::Failed, $this->reader()->participantsOf(self::EVENT)->outcome);
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'not_a_source',
        );
    }

    public function test_a_source_that_cannot_be_built_fails_the_read_without_its_message(): void
    {
        $this->bindSource('game-tables', static fn (): never => throw new RuntimeException('secret@example.test'));
        $log = Log::spy();

        $this->assertSame(EventParticipantsOutcome::Failed, $this->reader()->participantsOf(self::EVENT)->outcome);
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'unbuildable'
                && $context['exception'] === RuntimeException::class
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'secret@example.test'),
        );
    }

    public function test_a_failure_is_warned_once_a_day(): void
    {
        $this->bindSource('game-tables', static fn (): never => throw new RuntimeException('no database'));
        $log = Log::spy();
        $reader = $this->reader();

        $reader->participantsOf(self::EVENT);
        $reader->participantsOf(self::EVENT);

        $log->shouldHaveReceived('warning')->once();
    }

    public function test_a_guest_whose_email_belongs_to_one_of_the_accounts_is_reached_by_the_account(): void
    {
        [$ana] = $this->accounts(1);
        $email = (string) UserModel::query()->whereKey($ana)->value('email');
        $this->register('event-registrations', new EventParticipantsDTO([$ana]));
        $this->register('game-tables', new EventParticipantsDTO(guests: [
            new EventGuestDTO('7', 'Ana', strtoupper($email)),
            new EventGuestDTO('8', 'Luis', 'luis@example.test'),
        ]));

        $result = $this->reader()->participantsOf(self::EVENT);

        $this->assertSame([$ana], $result->userIds);
        $this->assertSame(['game-tables:8'], array_map(static fn (EventGuestDTO $guest): string => $guest->reference, $result->guests));
    }

    public function test_accounts_that_cannot_be_read_fail_the_read_instead_of_going_unfiltered(): void
    {
        [$ana] = $this->accounts(1);
        $this->register('event-registrations', new EventParticipantsDTO([$ana]));
        UserModel::addGlobalScope('unreadable', static fn ($query) => $query->whereRaw('no_such_column = 1'));
        $log = Log::spy();

        try {
            $result = $this->reader()->participantsOf(self::EVENT);
        } finally {
            UserModel::clearBootedModels();
        }

        $this->assertSame(EventParticipantsOutcome::Failed, $result->outcome);
        $this->assertSame(0, $result->count());
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'accounts_unreadable'
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'no_such_column'),
        );
    }

    public function test_a_source_answering_something_else_fails_the_read(): void
    {
        $this->bindSource('game-tables', static fn (): EventParticipantSourceInterface => new class extends FakeEventParticipantSource
        {
            public function participantsOf(string $eventId): EventParticipantsDTO
            {
                /** @phpstan-ignore return.type (what a careless source could answer) */
                return null;
            }
        });

        $this->assertSame(EventParticipantsOutcome::Failed, $this->reader()->participantsOf(self::EVENT)->outcome);
    }

    public function test_a_broken_module_fails_the_read_even_when_its_sources_answer(): void
    {
        [$ana] = $this->accounts(1);
        $source = $this->register('game-tables', new EventParticipantsDTO([$ana]));
        $this->modulesNotRunning = static fn (): ModulesNotRunningDTO => new ModulesNotRunningDTO([], ['game-tables']);
        $log = Log::spy();

        $result = $this->reader()->participantsOf(self::EVENT);

        $this->assertSame([EventParticipantsOutcome::Failed, 0], [$result->outcome, $result->totalCount()]);
        $this->assertSame([], $source->asked);
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context === ['module' => 'game-tables', 'reason' => 'module_not_loaded'],
        );
    }

    public function test_a_broken_module_nobody_asked_fails_the_read(): void
    {
        $this->modulesNotRunning = static fn (): ModulesNotRunningDTO => new ModulesNotRunningDTO([], ['game-tables']);

        $this->assertSame(EventParticipantsOutcome::Failed, $this->reader()->participantsOf(self::EVENT)->outcome);
    }

    public function test_a_broken_module_that_offers_no_source_does_not_fail_the_read(): void
    {
        [$ana] = $this->accounts(1);
        $this->register('event-registrations', new EventParticipantsDTO([$ana]));
        $this->registry->markWithoutSources('newsletter');
        $this->modulesNotRunning = static fn (): ModulesNotRunningDTO => new ModulesNotRunningDTO([], ['newsletter']);
        $log = Log::spy();

        $this->assertSame([$ana], $this->reader()->participantsOf(self::EVENT)->userIds);
        $log->shouldNotHaveReceived('warning');
    }

    public function test_a_module_turned_off_or_uninstalled_does_not_fail_the_read(): void
    {
        $this->modulesNotRunning = static fn (): ModulesNotRunningDTO => new ModulesNotRunningDTO(['Mesas', 'tournaments'], [], ['Mesas']);

        $this->assertTrue($this->reader()->participantsOf(self::EVENT)->isRead());
    }

    public function test_a_hook_that_threw_fails_the_read(): void
    {
        $this->registry->markUnreadable('game-tables');
        $log = Log::spy();

        $this->assertSame(EventParticipantsOutcome::Failed, $this->reader()->participantsOf(self::EVENT)->outcome);
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context === ['module' => 'game-tables', 'reason' => 'unreadable_hook'],
        );
    }

    public function test_modules_that_cannot_be_read_fail_the_read_without_the_message(): void
    {
        $this->modulesNotRunning = static fn (): never => throw new RuntimeException('secret@example.test');
        $log = Log::spy();

        $this->assertSame(EventParticipantsOutcome::Failed, $this->reader()->participantsOf(self::EVENT)->outcome);
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context === ['reason' => 'modules_unreadable', 'exception' => RuntimeException::class],
        );
    }

    public function test_modules_ask_the_reader_itself_which_erased_guests_count_already(): void
    {
        $this->assertSame($this->app->make(EventParticipantsInterface::class), $this->app->make(ErasedEventGuestsInterface::class));
    }

    public function test_an_erased_guest_still_named_by_another_registration_counts_already(): void
    {
        $this->register('game-tables', new EventParticipantsDTO(guests: [new EventGuestDTO('8', 'Ana', 'Ana@Example.test')]));

        $this->assertSame(['7'], $this->reader()->countedAlready([
            new ErasedEventGuestDTO('7', self::EVENT, 'ana@example.test'),
            new ErasedEventGuestDTO('9', self::EVENT, 'luis@example.test'),
        ]));
    }

    public function test_an_erased_guest_who_also_came_with_an_account_counts_already_even_deactivated(): void
    {
        [$ana, $luis, $eva] = $this->accounts(3);
        $emails = UserModel::query()->whereKey([$ana, $luis, $eva])->pluck('email', 'id');
        $this->register('event-registrations', new EventParticipantsDTO([$ana, $luis]));
        UserModel::query()->whereKey($luis)->firstOrFail()->delete();

        // Eva has an account, but did not take part in the event with it
        $this->assertSame(['1', '2'], $this->reader()->countedAlready([
            new ErasedEventGuestDTO('1', self::EVENT, strtoupper((string) $emails[$ana])),
            new ErasedEventGuestDTO('2', self::EVENT, (string) $emails[$luis]),
            new ErasedEventGuestDTO('3', self::EVENT, (string) $emails[$eva]),
        ]));
    }

    public function test_of_several_registrations_erased_at_once_the_first_of_each_person_and_event_counts(): void
    {
        $other = (string) Str::uuid7();

        $this->assertSame(['2', '4'], $this->reader()->countedAlready([
            new ErasedEventGuestDTO('1', self::EVENT, 'ana@example.test'),
            new ErasedEventGuestDTO('2', strtoupper(self::EVENT), 'ANA@example.test'),
            new ErasedEventGuestDTO('3', $other, 'ana@example.test'),
            new ErasedEventGuestDTO('4', self::EVENT, 'ana@example.test'),
            new ErasedEventGuestDTO('5', self::EVENT, 'luis@example.test'),
        ]));
    }

    public function test_what_is_no_address_never_told_anybody_apart(): void
    {
        $this->assertSame([], $this->reader()->countedAlready([
            new ErasedEventGuestDTO('1', self::EVENT, 'ana'),
            new ErasedEventGuestDTO('2', self::EVENT, 'ana'),
            new ErasedEventGuestDTO('3', 'not-an-event', 'ana@example.test'),
            new ErasedEventGuestDTO('4', 'not-an-event', 'ana@example.test'),
        ]));
    }

    public function test_with_participants_that_cannot_be_read_only_the_erased_ones_are_compared(): void
    {
        $this->register('game-tables', new EventParticipantsDTO(guests: [new EventGuestDTO('8', 'Ana', 'ana@example.test')]));
        $this->bindSource('tournaments', static fn (): never => throw new RuntimeException('no database'));

        $this->assertSame(['2'], $this->reader()->countedAlready([
            new ErasedEventGuestDTO('1', self::EVENT, 'ana@example.test'),
            new ErasedEventGuestDTO('2', self::EVENT, 'ana@example.test'),
        ]));
    }

    public function test_a_source_whose_query_fails_does_not_stop_the_erasure(): void
    {
        [$ana] = $this->accounts(1);
        $this->bindSource('game-tables', static fn (): EventParticipantSourceInterface => new class extends FakeEventParticipantSource
        {
            public function participantsOf(string $eventId): EventParticipantsDTO
            {
                DB::table('no_such_table')->get();

                return new EventParticipantsDTO;
            }
        });

        DB::transaction(function () use ($ana): void {
            DB::table('users')->where('id', $ana)->update(['name' => 'Erased']);
            $this->assertSame([], $this->reader()->countedAlready([new ErasedEventGuestDTO('1', self::EVENT, 'ana@example.test')]));
            DB::table('users')->where('id', $ana)->update(['display_name' => null]);
        });

        $this->assertSame('Erased', DB::table('users')->where('id', $ana)->value('name'));
    }

    public function test_the_total_of_an_event_stays_the_same_while_two_modules_erase_the_same_guest(): void
    {
        $ana = static fn (string $reference): EventGuestDTO => new EventGuestDTO($reference, 'Ana', 'ana@example.test');
        $tables = $this->register('game-tables', new EventParticipantsDTO(guests: [$ana('1'), $ana('2')]));
        $tournaments = $this->register('tournaments', new EventParticipantsDTO(guests: [$ana('3')]));
        $reader = $this->reader();
        $totals = [$reader->participantsOf(self::EVENT)->totalCount()];

        // Each module erases, asks, and leaves out of its number the ones it is answered
        $steps = [
            [$tables, new EventParticipantsDTO(guests: [$ana('2')]), ['1'], new EventParticipantsDTO(guests: [$ana('2')])],
            [$tables, new EventParticipantsDTO, ['2'], new EventParticipantsDTO],
            [$tournaments, new EventParticipantsDTO, [], new EventParticipantsDTO(unidentified: 1)],
        ];
        foreach ($steps as $step => [$source, $erased, $expected, $marked]) {
            $source->set(self::EVENT, $erased);
            $this->assertSame($expected, $reader->countedAlready([new ErasedEventGuestDTO((string) ($step + 1), self::EVENT, 'ana@example.test')]));
            $source->set(self::EVENT, $marked);
            $totals[] = $reader->participantsOf(self::EVENT)->totalCount();
        }

        $this->assertSame([1, 1, 1, 1], $totals);
    }

    /**
     * @return list<string>
     */
    private function accounts(int $count): array
    {
        return array_values(array_map(
            static fn (UserModel $user): string => (string) $user->id,
            UserModel::factory()->count($count)->create()->all(),
        ));
    }

    private function register(?string $module, EventParticipantsDTO $participants): FakeEventParticipantSource
    {
        $source = new FakeEventParticipantSource([self::EVENT => $participants]);
        $this->bindSource($module, static fn (): FakeEventParticipantSource => $source);

        return $source;
    }

    private function bindSource(?string $module, Closure $build): void
    {
        $class = self::SOURCE_CLASSES[$this->bindings++];
        $this->app->bind($class, $build);
        $this->registry->register($class, $module);
    }

    private function reader(): EventParticipantsReader
    {
        return new EventParticipantsReader(
            $this->registry,
            $this->app,
            new DailyWarnings(EventParticipantsReader::WARNING_PREFIX, static fn (): Repository => new Repository(new ArrayStore)),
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
}
