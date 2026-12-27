<?php

declare(strict_types=1);

namespace Tests\Feature\SiteNotifications;

use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\DTOs\MailDigestLineDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Mail\Services\MailPreferenceServiceInterface;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Application\SiteNotifications\Contracts\NamedPeopleSourceInterface;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Application\SiteNotifications\Services\NamedPeopleCheckInterface;
use App\Application\SiteNotifications\Services\NamedPeopleSourceRegistryInterface;
use App\Application\SiteNotifications\Services\NoticesNamingPeopleInterface;
use App\Application\WebPush\Services\WebPushNotifierInterface;
use App\Domain\Mail\Enums\MailDelivery;
use App\Domain\Mail\Repositories\MailDigestItemRepositoryInterface;
use App\Domain\PersonalData\ValueObjects\PersonReference;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Tests\Support\Mail\DigestLineTestNotification;
use Tests\Support\SiteNotifications\AssertsNamedPeople;
use Tests\Support\SiteNotifications\ExampleGuestSource;
use Tests\Support\SiteNotifications\SiteTestNotification;
use Tests\TestCase;

/**
 * A notice that names a guest of a module, stored while their data was being erased (core#1216).
 */
final class NamedPeopleCheckTest extends TestCase
{
    use AssertsNamedPeople;
    use LazilyRefreshDatabase;

    private ?UserId $owner = null;

    protected function setUp(): void
    {
        parent::setUp();

        ExampleGuestSource::up();
        $this->app->make(MailCategoryRegistryInterface::class)->register(
            MailCategoryDTO::optional(key: 'example.replies', section: 'Example', label: 'Replies', description: 'D', digestible: true, site: true),
            'example',
        );
    }

    public function test_somebody_erased_meanwhile_is_forgotten_and_the_rest_stay(): void
    {
        [$gone, $here] = [ExampleGuestSource::guest(), ExampleGuestSource::guest()];
        // Of a type nobody answers for
        $unknown = PersonReference::of('forum.post-excerpt', (string) Str::uuid());
        foreach ([$gone, $here, $unknown] as $person) {
            $this->keepNoticesNaming($person);
        }
        ExampleGuestSource::anonymize($gone);

        $this->assertFalse($this->people()->afterStoring([$here, $unknown]));
        $this->assertTrue($this->people()->afterStoring([$gone]));

        $this->assertNoNoticeNames($gone);
        $this->assertSame([[1, 1], [1, 1]], [$this->noticesNaming($here), $this->noticesNaming($unknown)]);
    }

    public function test_a_check_that_fails_forgets_nothing_and_the_sweep_sees_to_it(): void
    {
        $gone = ExampleGuestSource::guest();
        $this->keepNoticesNaming($gone);
        ExampleGuestSource::anonymize($gone);
        ExampleGuestSource::$answer = static fn (): never => throw new RuntimeException('Ana');

        $this->assertFalse($this->people()->afterStoring([$gone]));
        $this->assertSame([ExampleGuestSource::TYPE], $this->people()->sweep()->failed);
        $this->assertSame([1, 1], $this->noticesNaming($gone));

        ExampleGuestSource::$answer = null;
        $this->assertSame(1, $this->people()->sweep()->forgotten);
        $this->assertNoNoticeNames($gone);
    }

    public function test_the_notice_and_the_line_of_somebody_erased_meanwhile_reach_nobody(): void
    {
        $guest = ExampleGuestSource::guest();
        ExampleGuestSource::anonymize($guest);
        $this->mock(WebPushNotifierInterface::class)->shouldNotReceive('notify');
        [$bell, $digest] = [UserModel::factory()->create(), UserModel::factory()->create()];
        $this->app->make(MailPreferenceServiceInterface::class)->update($digest, ['example.replies' => MailDelivery::Digest]);
        $sent = [];
        Event::listen(NotificationSent::class, static function (NotificationSent $event) use (&$sent): void {
            $sent[] = [$event->channel, $event->response];
        });

        // Built before the erasure ended, so they still have the name
        $bell->notify($this->noticeNaming($guest));
        $digest->notify(new DigestLineTestNotification('example.replies', new MailDigestLineDTO('Ana gana', namedPeople: [$guest])));

        $this->assertNoNoticeNames($guest);
        // Nor does the line go out as a mail of its own
        $this->assertSame([[HasSiteNotification::CHANNEL, null]], $sent);
    }

    public function test_the_notice_of_somebody_still_there_goes_on(): void
    {
        $guest = ExampleGuestSource::guest();
        $this->mock(WebPushNotifierInterface::class)->shouldReceive('notify')->once();

        UserModel::factory()->create()->notify($this->noticeNaming($guest));

        $this->assertSame([1, 0], $this->noticesNaming($guest));
        $this->assertSame([[(string) $guest->id()]], ExampleGuestSource::$asked);
    }

    public function test_inside_a_transaction_it_waits_for_the_commit(): void
    {
        $guest = ExampleGuestSource::guest();
        ExampleGuestSource::anonymize($guest);
        $owner = UserModel::factory()->create();

        DB::transaction(function () use ($owner, $guest): void {
            $owner->notify($this->noticeNaming($guest));
            $this->assertSame([], ExampleGuestSource::$asked, 'The erasure could wait for this transaction.');
        });

        $this->assertNoNoticeNames($guest);
        $this->assertCount(1, ExampleGuestSource::$asked);
    }

    public function test_a_transaction_undone_asks_nobody(): void
    {
        $owner = UserModel::factory()->create();

        DB::beginTransaction();
        $owner->notify($this->noticeNaming(ExampleGuestSource::guest()));
        DB::rollBack();

        $this->assertSame([], ExampleGuestSource::$asked);
    }

    /**
     * @return array<string, array{Closure(list<string>): mixed}>
     */
    public static function brokenAnswers(): array
    {
        return [
            'it throws' => [static fn (): never => throw new RuntimeException('Ana García, ana@example.test')],
            'not a list' => [static fn (): null => null],
            'not ids' => [static fn (): array => [new stdClass]],
        ];
    }

    /**
     * @param  Closure(list<string>): mixed  $answer
     */
    #[DataProvider('brokenAnswers')]
    public function test_a_broken_answer_costs_neither_the_delivery_nor_any_notice_and_is_logged_without_data(Closure $answer): void
    {
        $guest = ExampleGuestSource::guest();
        ExampleGuestSource::$answer = $answer;
        $log = Log::spy();
        $this->mock(WebPushNotifierInterface::class)->shouldReceive('notify')->once();

        UserModel::factory()->create()->notify($this->noticeNaming($guest));

        $this->assertSame([1, 0], $this->noticesNaming($guest));
        $log->shouldHaveReceived('warning')->once()->withArgs(static fn (string $message, array $context): bool => $context['type'] === ExampleGuestSource::TYPE
            && array_keys($context) === ['module', 'type', 'reason', 'exception']
            && ! Str::contains($message.json_encode($context), ['Ana', (string) $guest->id()]));
    }

    public function test_only_an_id_asked_for_counts_whatever_its_capitals(): void
    {
        [$here, $gone] = [ExampleGuestSource::guest(), ExampleGuestSource::guest()];
        $this->keepNoticesNaming($here);
        $this->keepNoticesNaming($gone);
        ExampleGuestSource::$answer = static fn (): array => [strtoupper((string) $here->id()), (string) Str::uuid()];

        $this->people()->afterStoring([$here, $gone]);

        $this->assertSame([1, 1], $this->noticesNaming($here));
        $this->assertNoNoticeNames($gone);
    }

    /**
     * @return array<string, array{Closure(NamedPeopleSourceRegistryInterface): void}>
     */
    public static function brokenModules(): array
    {
        $copy = new class
        {
            public function type(): string
            {
                return ExampleGuestSource::TYPE;
            }
        };

        return [
            'two sources of one type' => [static fn (NamedPeopleSourceRegistryInterface $registry) => $registry->registerMany(['example.copy'], ExampleGuestSource::MODULE)],
            'a class that is no source' => [static fn (NamedPeopleSourceRegistryInterface $registry) => $registry->registerMany([$copy::class], 'other')],
            'a type of another module' => [static fn (NamedPeopleSourceRegistryInterface $registry) => $registry->registerMany([ExampleGuestSource::class], 'other')],
            'a class that cannot be built' => [static fn (NamedPeopleSourceRegistryInterface $registry) => $registry->registerMany(['Nobody\\Wrote\\This'], 'other')],
            'a hook that throws' => [static fn (NamedPeopleSourceRegistryInterface $registry) => $registry->markUnreadable('other')],
        ];
    }

    /**
     * @param  Closure(NamedPeopleSourceRegistryInterface): void  $break
     */
    #[DataProvider('brokenModules')]
    public function test_a_module_that_cannot_answer_is_told_of_and_forgets_nobody(Closure $break): void
    {
        $this->app->bind('example.copy', ExampleGuestSource::class);
        $break($this->app->make(NamedPeopleSourceRegistryInterface::class));
        $theirs = PersonReference::of('other.guest', (string) Str::uuid());
        $this->keepNoticesNaming($theirs);
        $log = Log::spy();

        $this->assertFalse($this->people()->afterStoring([$theirs]));
        $swept = $this->people()->sweep();

        $this->assertCount(1, $swept->failed);
        $this->assertSame([1, 1], $this->noticesNaming($theirs));
        $log->shouldHaveReceived('warning')->once();
    }

    public function test_the_sweep_goes_over_everybody_of_the_type_and_nobody_else(): void
    {
        $gone = [];
        for ($i = 0; $i < 501; $i++) {
            $gone[] = PersonReference::of(ExampleGuestSource::TYPE, (string) Str::uuid());
        }
        $here = ExampleGuestSource::guest();
        $other = PersonReference::of('example.guests', (string) Str::uuid());
        $this->keepNoticesNaming($here);
        $this->keepNoticesNaming($other);
        foreach ($gone as $person) {
            $this->line($person);
        }

        $swept = $this->people()->sweep();

        $this->assertSame([501, []], [$swept->forgotten, $swept->failed]);
        $this->assertCount(2, ExampleGuestSource::$asked);
        $this->assertSame([[1, 1], [1, 1]], [$this->noticesNaming($here), $this->noticesNaming($other)]);
        $this->assertSame(2, DB::table('user_mail_digest_items')->count());
    }

    /** The `_` of a type matches any character in a LIKE */
    public function test_the_sweep_never_takes_one_type_for_another(): void
    {
        $this->app->bind(ExampleGuestSource::class, static fn (): NamedPeopleSourceInterface => new class implements NamedPeopleSourceInterface
        {
            public function type(): string
            {
                return 'example.a_b';
            }

            public function table(): string
            {
                return ExampleGuestSource::TABLE;
            }

            public function stillSomebody(array $ids): array
            {
                throw new RuntimeException('Nobody of this type is named.');
            }
        });
        $this->keepNoticesNaming($other = PersonReference::of('example.a-b', (string) Str::uuid()));

        $this->assertSame([], $this->people()->sweep()->failed);
        $this->assertSame([1, 1], $this->noticesNaming($other));
    }

    public function test_the_command_says_what_it_did_and_whom_it_could_not_ask(): void
    {
        $gone = ExampleGuestSource::guest();
        $this->keepNoticesNaming($gone);
        ExampleGuestSource::anonymize($gone);

        $this->command('People forgotten: 1');
        ExampleGuestSource::$answer = static fn (): never => throw new RuntimeException('Ana');
        $this->keepNoticesNaming($gone);
        $this->command('Could not be asked, the log says why: '.ExampleGuestSource::TYPE);
    }

    /** The digests send what was kept before the hour: what the check left then is gone by the time they do */
    public function test_it_runs_every_hour_just_before_the_digests(): void
    {
        $at = fn (string $command): array => array_values(array_map(
            static fn (ScheduledEvent $event): string => $event->expression,
            array_filter($this->app->make(Schedule::class)->events(), static fn (ScheduledEvent $event): bool => str_contains((string) $event->command, $command)),
        ));

        $this->assertSame([['2 * * * *'], ['5 * * * *']], [$at('site-notifications:recheck-people'), $at('mail:send-digests')]);
    }

    public function test_a_module_that_always_fails_is_told_of_once_a_day_not_once_per_recipient(): void
    {
        ExampleGuestSource::$answer = static fn (): never => throw new RuntimeException('Ana');
        $log = Log::spy();

        foreach (UserModel::factory()->count(2)->create() as $owner) {
            $owner->notify($this->noticeNaming(ExampleGuestSource::guest(), ExampleGuestSource::guest()));
        }
        $this->people()->sweep();

        $log->shouldHaveReceived('warning')->once()->withArgs(static fn (string $message, array $context): bool => $context === [
            'module' => ExampleGuestSource::MODULE,
            'type' => ExampleGuestSource::TYPE,
            'reason' => 'failed',
            'exception' => RuntimeException::class,
        ]);
    }

    /**
     * @return array<string, array{Closure(PersonReference, string): mixed}> what each does before it forgets the notices
     */
    public static function erasuresThatHoldTheRecord(): array
    {
        return [
            'it empties the record' => [ExampleGuestSource::anonymize(...)],
            'it leaves what was already empty' => [static fn (PersonReference $guest) => DB::table(ExampleGuestSource::TABLE)->where('id', $guest->id())->update(['name' => 'Ana'])],
            'it deletes the record' => [static fn (PersonReference $guest) => DB::table(ExampleGuestSource::TABLE)->where('id', $guest->id())->delete()],
            'it deletes what the record hangs from' => [static fn (PersonReference $guest, string $tableId) => DB::table(ExampleGuestSource::PARENTS)->where('id', $tableId)->delete()],
        ];
    }

    /**
     * @param  Closure(PersonReference, string): mixed  $hold
     */
    #[DataProvider('erasuresThatHoldTheRecord')]
    public function test_a_module_can_check_that_its_erasure_leaves_nobody_named(Closure $hold): void
    {
        [$guest, $tableId] = $this->guestOfATable();

        $this->assertErasureLeavesNobodyNamed($guest, $this->erasure($guest, static fn () => $hold($guest, $tableId)));
    }

    public function test_the_check_for_modules_takes_a_lock_for_a_hold(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Row locks need PostgreSQL');
        }

        [$guest, $other] = [ExampleGuestSource::guest(), ExampleGuestSource::guest()];
        $lock = static fn (PersonReference $person): mixed => DB::table(ExampleGuestSource::TABLE)->where('id', $person->id())->lockForUpdate()->value('id');

        $this->assertErasureLeavesNobodyNamed($guest, $this->erasure($guest, static fn () => $lock($guest)));
        // In a part of the erasure that ended well, its transaction still has it
        $this->assertErasureLeavesNobodyNamed($other, $this->erasure($other, static fn () => DB::transaction(static fn () => $lock($other))));
    }

    /**
     * @return array<string, array{Closure(PersonReference): mixed}>
     */
    public static function erasuresThatDoNotHoldIt(): array
    {
        return [
            'nothing' => [static fn () => null],
            'an update of no row' => [static fn () => DB::table(ExampleGuestSource::TABLE)->where('name', 'Nadie')->update(['name' => 'Invitado/a'])],
            'only a look' => [static fn (PersonReference $guest) => DB::table(ExampleGuestSource::TABLE)->where('id', $guest->id())->value('id')],
            'an update of somebody else' => [static fn () => ExampleGuestSource::anonymize(ExampleGuestSource::guest())],
            'a lock on somebody else' => [static fn () => DB::table(ExampleGuestSource::TABLE)->where('id', ExampleGuestSource::guest()->id())->lockForUpdate()->value('id')],
        ];
    }

    /**
     * @param  Closure(PersonReference): mixed  $before
     */
    #[DataProvider('erasuresThatDoNotHoldIt')]
    public function test_the_check_for_modules_finds_an_erasure_that_forgets_before_it_holds_the_record(Closure $before): void
    {
        $guest = ExampleGuestSource::guest();

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('before it forgets');

        $this->assertErasureLeavesNobodyNamed($guest, $this->erasure($guest, static fn () => $before($guest)));
    }

    /**
     * The transaction of the test would keep any lock: on a site these are gone before the notices are.
     *
     * @return array<string, array{Closure(Closure(): mixed, Closure(): mixed): mixed}> what each does with the lock and then the rest
     */
    public static function locksLetGoTooSoon(): array
    {
        return [
            'no transaction' => [static function (Closure $lock, Closure $rest): void {
                $lock();
                $rest();
            }],
            'a transaction of its own' => [static function (Closure $lock, Closure $rest): void {
                DB::transaction(static fn (): mixed => DB::transaction(static fn (): mixed => $lock()));
                DB::transaction(static fn (): mixed => $rest());
            }],
            'a savepoint undone' => [static fn (Closure $lock, Closure $rest) => DB::transaction(static function () use ($lock, $rest): void {
                DB::beginTransaction();
                $lock();
                DB::rollBack();
                $rest();
            })],
            'and then a lock on somebody else' => [static function (Closure $lock, Closure $rest): void {
                DB::transaction(static fn (): mixed => $lock());
                DB::transaction(static function () use ($rest): void {
                    DB::table(ExampleGuestSource::TABLE)->where('id', ExampleGuestSource::guest()->id())->lockForUpdate()->value('id');
                    $rest();
                });
            }],
        ];
    }

    /**
     * @param  Closure(Closure(): mixed, Closure(): mixed): mixed  $erase
     */
    #[DataProvider('locksLetGoTooSoon')]
    public function test_the_check_for_modules_finds_a_lock_let_go_before_it_forgets(Closure $erase): void
    {
        $guest = ExampleGuestSource::guest();

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('before it forgets');

        $this->assertErasureLeavesNobodyNamed($guest, static fn () => $erase(
            static fn () => DB::table(ExampleGuestSource::TABLE)->where('id', $guest->id())->lockForUpdate()->value('id'),
            static function () use ($guest): void {
                app(NoticesNamingPeopleInterface::class)->forget([$guest]);
                ExampleGuestSource::anonymize($guest);
            },
        ));
    }

    /**
     * @param  Closure(): mixed  $first  what it does before it forgets the notices and empties the record
     * @return Closure(): mixed
     */
    private function erasure(PersonReference $guest, Closure $first): Closure
    {
        return static fn () => DB::transaction(static function () use ($guest, $first): void {
            $first();
            app(NoticesNamingPeopleInterface::class)->forget([$guest]);
            ExampleGuestSource::anonymize($guest);
        });
    }

    /**
     * @return array{PersonReference, string}
     */
    private function guestOfATable(): array
    {
        DB::table(ExampleGuestSource::PARENTS)->insert(['id' => $tableId = (string) Str::uuid()]);

        return [ExampleGuestSource::guest($tableId), $tableId];
    }

    private function command(string $output): void
    {
        $command = $this->artisan('site-notifications:recheck-people');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutput($output)->assertExitCode(Command::SUCCESS)->run();
    }

    private function noticeNaming(PersonReference ...$people): SiteTestNotification
    {
        return new SiteTestNotification('example.replies', new SiteNotificationDTO(title: 'Ana gana', url: '/', namedPeople: array_values($people)));
    }

    private function line(PersonReference $person): void
    {
        $this->owner ??= UserId::fromString((string) UserModel::factory()->create()->id);
        $this->app->make(MailDigestItemRepositoryInterface::class)->add($this->owner, 'example.replies', 'Ana gana', null, null, null, null, [$person]);
    }

    private function people(): NamedPeopleCheckInterface
    {
        return $this->app->make(NamedPeopleCheckInterface::class);
    }
}
