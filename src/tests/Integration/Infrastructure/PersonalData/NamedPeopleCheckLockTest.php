<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\PersonalData;

use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Application\SiteNotifications\Services\NamedPeopleCheckInterface;
use App\Domain\PersonalData\ValueObjects\PersonReference;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\SiteNotifications\NamedPeopleCheck;
use Closure;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\SiteNotifications\ErasureElsewhere;
use Tests\Support\SiteNotifications\ExampleGuestSource;
use Tests\Support\SiteNotifications\SiteTestNotification;
use Tests\TestCase;

/**
 * A notice that names a guest of a module, stored after the erasure forgot the notices and before it
 * ended (core#1216). Seen from another process or a second connection, on PostgreSQL only: SQLite has no row locks. The
 * rows are committed, so both see them, and deleted at the end.
 */
final class NamedPeopleCheckLockTest extends TestCase
{
    use RefreshDatabase;

    private const string SECOND = 'named_people_check_lock';

    /** @var list<string> */
    protected array $connectionsToTransact = [];

    private PersonReference $guest;

    private ?UserModel $owner = null;

    /** @var list<string> */
    private array $handlesBefore = [];

    protected function setUp(): void
    {
        // Before the application boots, as PersonalDataErasureLockTest explains
        $connection = getenv('DB_CONNECTION') ?: ($_ENV['DB_CONNECTION'] ?? '');
        if ($connection !== 'pgsql') {
            $this->markTestSkipped('Row locks need PostgreSQL');
        }

        parent::setUp();

        config(['database.connections.'.self::SECOND => config('database.connections.'.config('database.default'))]);
        DB::connection(self::SECOND)->statement("SET lock_timeout = '300ms'");
        // It stands for another process: with a shared manager, what it leaves for after its commit would wait for this one's
        DB::connection(self::SECOND)->setTransactionManager(new DatabaseTransactionsManager);
        $this->handlesBefore = array_values(DB::table('user_profile_handles')->pluck('handle_hash')->map(static fn (mixed $hash): string => (string) $hash)->all());
        ExampleGuestSource::up();
        $this->app->make(MailCategoryRegistryInterface::class)->register(
            MailCategoryDTO::optional(key: 'example.replies', section: 'Example', label: 'Replies', description: 'D', site: true),
            'example',
        );
        $this->guest = ExampleGuestSource::guest();
        $this->owner = UserModel::factory()->create();
    }

    protected function tearDown(): void
    {
        if ($this->app !== null) {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            ExampleGuestSource::down();
            // Its notices go with it. The history of addresses outlives accounts on purpose: only this test's own go
            $this->owner?->forceDelete();
            DB::table('user_profile_handles')->whereNotIn('handle_hash', $this->handlesBefore)->delete();
            DB::purge(self::SECOND);
        }

        parent::tearDown();
    }

    public function test_a_notice_stored_behind_an_erasure_waits_for_it_and_goes_with_it(): void
    {
        $log = Log::spy();
        $erasure = ErasureElsewhere::start($this->guest);

        $this->owner?->notify($this->noticeNaming($this->guest));

        $this->assertSame('', $erasure->end());
        $this->assertSame([[(string) $this->guest->id()]], ExampleGuestSource::$asked);
        $this->assertSame(0, $this->notices());
        $log->shouldNotHaveReceived('warning');
    }

    /**
     * An erasure may take the rows of two people in any order: whoever waits for the second with the
     * first one held would wait in a circle with it.
     */
    public function test_two_people_erased_in_the_other_order_wait_for_nobody(): void
    {
        $log = Log::spy();
        $guests = [$this->guest, ExampleGuestSource::guest()];
        usort($guests, static fn (PersonReference $a, PersonReference $b): int => $a->id() <=> $b->id());
        $erasure = ErasureElsewhere::start($guests[1], $guests[0]);

        $this->owner?->notify($this->noticeNaming(...$guests));

        $this->assertSame('', $erasure->end());
        $log->shouldNotHaveReceived('warning');
        $this->assertSame(0, $this->notices());
    }

    public function test_it_gives_up_on_an_erasure_that_does_not_end_and_the_sweep_sees_to_it(): void
    {
        $log = Log::spy();
        $this->app->when(NamedPeopleCheck::class)->needs('$waitMs')->give(static fn (): int => 700);
        DB::connection(self::SECOND)->statement("SET lock_timeout = '8s'");
        $guests = [$this->guest, ...array_map(static fn (): PersonReference => ExampleGuestSource::guest(), range(1, 4))];

        // The erasure under way, on this connection
        DB::beginTransaction();
        array_map(ExampleGuestSource::anonymize(...), $guests);

        $started = microtime(true);
        $this->onSecond(fn () => $this->owner?->notify($this->noticeNaming(...$guests)));

        // One limit for the five of them, which would be 3.5 seconds with one each. It costs the delivery
        // nothing, the notice is there, and the connection goes on with its own limit
        $this->assertLessThan(3, microtime(true) - $started);
        $this->assertSame('8s', DB::connection(self::SECOND)->scalar('show lock_timeout'));
        $log->shouldHaveReceived('warning')->once()->withArgs(static fn (string $message, array $context): bool => $context === [
            'module' => ExampleGuestSource::MODULE,
            'type' => ExampleGuestSource::TYPE,
            'reason' => 'still_held',
            'exception' => QueryException::class,
        ]);
        $this->assertSame([], ExampleGuestSource::$asked);
        $this->assertSame(1, $this->notices());

        DB::commit();
        $this->assertSame(5, $this->onSecond(fn () => $this->app->make(NamedPeopleCheckInterface::class)->sweep())->forgotten);
        $this->assertSame(0, $this->notices());
    }

    /** Somebody else's transaction has the notice: the person is known to be nobody all the same */
    public function test_a_notice_it_cannot_delete_in_time_is_told_to_nobody(): void
    {
        $this->app->when(NamedPeopleCheck::class)->needs('$waitMs')->give(static fn (): int => 300);
        $this->owner?->notify($this->noticeNaming($this->guest));
        ExampleGuestSource::anonymize($this->guest);
        DB::connection(self::SECOND)->statement("SET lock_timeout = '8s'");

        DB::beginTransaction();
        DB::table('site_notifications')->lockForUpdate()->pluck('id');
        $gone = $this->onSecond(fn () => $this->app->make(NamedPeopleCheckInterface::class)->afterStoring([$this->guest]));

        $this->assertTrue($gone);
        $this->assertSame(1, $this->notices());
    }

    public function test_once_the_erasure_ends_the_check_sees_what_it_left(): void
    {
        ExampleGuestSource::anonymize($this->guest);

        $gone = $this->onSecond(fn () => $this->app->make(NamedPeopleCheckInterface::class)->afterStoring([$this->guest]));

        $this->assertTrue($gone);
        $this->assertSame('300ms', DB::connection(self::SECOND)->scalar('show lock_timeout'), 'The limit of the check stays on the connection.');
    }

    /**
     * An erasure takes the account, the records and then the notices. The check holds one record at a
     * time and nothing else, so neither can wait for something the other has.
     */
    public function test_while_it_asks_it_holds_that_record_and_nothing_else(): void
    {
        $other = ExampleGuestSource::guest();
        $this->owner?->notify($this->noticeNaming($this->guest));
        $waits = [];
        ExampleGuestSource::$answer = function (array $ids) use (&$waits, $other): array {
            $waits[] = [
                'records' => array_values(array_filter(
                    [(string) $this->guest->id(), (string) $other->id()],
                    fn (string $id): bool => $this->waitsOnSecond(fn () => DB::table(ExampleGuestSource::TABLE)->where('id', $id)->update(['name' => 'Eva'])),
                )) === $ids,
                'account' => $this->waitsOnSecond(fn () => DB::table('users')->where('id', $this->owner?->id)->lockForUpdate()->value('id')),
                'notices' => $this->waitsOnSecond(static fn () => DB::table('site_notifications')->lockForUpdate()->pluck('id')),
            ];

            return $ids;
        };

        $this->app->make(NamedPeopleCheckInterface::class)->afterStoring([$this->guest, $other]);

        $this->assertSame(array_fill(0, 2, ['records' => true, 'account' => false, 'notices' => false]), $waits);
        $this->assertFalse($this->waitsOnSecond(fn () => ExampleGuestSource::anonymize($this->guest)), 'It is let go afterwards.');
    }

    private function noticeNaming(PersonReference ...$people): SiteTestNotification
    {
        return new SiteTestNotification('example.replies', new SiteNotificationDTO(title: 'Ana gana', url: '/', namedPeople: array_values($people)));
    }

    /** How many notices there are, each counted once */
    private function notices(): int
    {
        return DB::table('site_notifications')->count();
    }

    /**
     * @param  Closure(): mixed  $work
     */
    private function waitsOnSecond(Closure $work): bool
    {
        try {
            $this->onSecond($work);
        } catch (QueryException $exception) {
            $this->assertSame('55P03', $exception->getCode(), 'Expected a lock timeout');

            return true;
        }

        return false;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function onSecond(Closure $work): mixed
    {
        $first = DB::getDefaultConnection();
        DB::setDefaultConnection(self::SECOND);

        try {
            return $work();
        } finally {
            DB::setDefaultConnection($first);
        }
    }
}
