<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\PersonalData;

use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Application\SiteNotifications\Services\NamedPeopleCheckInterface;
use App\Application\SiteNotifications\Services\NoticesNamingPeopleInterface;
use App\Domain\PersonalData\ValueObjects\PersonReference;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\SiteNotifications\ExampleGuestSource;
use Tests\Support\SiteNotifications\SiteTestNotification;
use Tests\TestCase;

/**
 * A notice that names a guest of a module, stored after the erasure forgot the notices and before it
 * ended (core#1216). Seen from a second connection, on PostgreSQL only: SQLite has no row locks. The
 * rows are committed, so the database is migrated again for whatever test comes next.
 */
final class NamedPeopleCheckLockTest extends TestCase
{
    use RefreshDatabase;

    private const string SECOND = 'named_people_check_lock';

    /** @var list<string> */
    protected array $connectionsToTransact = [];

    private PersonReference $guest;

    private UserModel $owner;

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
            DB::purge(self::SECOND);
            RefreshDatabaseState::$migrated = false;
        }

        parent::tearDown();
    }

    public function test_a_notice_stored_behind_an_erasure_waits_for_it_and_never_keeps_the_name(): void
    {
        $log = Log::spy();

        // The erasure under way, on this connection: it has forgotten the notices there were
        DB::beginTransaction();
        ExampleGuestSource::anonymize($this->guest);
        $this->app->make(NoticesNamingPeopleInterface::class)->forget([$this->guest]);

        $this->onSecond(fn () => $this->owner->notify(new SiteTestNotification('example.replies', new SiteNotificationDTO(title: 'Ana gana', url: '/', namedPeople: [$this->guest]))));

        // It gave up waiting, which costs the delivery nothing: the notice is there, and nobody was asked too early
        $log->shouldHaveReceived('warning')->once()->withArgs(static fn (string $message, array $context): bool => $context['exception'] === QueryException::class);
        $this->assertSame([], ExampleGuestSource::$asked);
        $this->assertSame(1, $this->notices());

        DB::commit();
        $this->assertSame(1, $this->onSecond(fn () => $this->app->make(NamedPeopleCheckInterface::class)->sweep())->forgotten);
        $this->assertSame(0, $this->notices());
    }

    public function test_once_the_erasure_ends_the_check_sees_what_it_left(): void
    {
        ExampleGuestSource::anonymize($this->guest);

        $gone = $this->onSecond(fn () => $this->app->make(NamedPeopleCheckInterface::class)->afterStoring([$this->guest]));

        $this->assertTrue($gone);
    }

    /**
     * An erasure takes the account, the record and then the notices. The check holds the record alone,
     * so neither can wait for something the other has.
     */
    public function test_while_it_asks_it_holds_the_record_and_nothing_else(): void
    {
        $check = $this->app->make(NamedPeopleCheckInterface::class);
        $this->owner->notify(new SiteTestNotification('example.replies', new SiteNotificationDTO(title: 'Ana gana', url: '/', namedPeople: [$this->guest])));
        $waits = [];
        ExampleGuestSource::$answer = function (array $ids) use (&$waits): array {
            $waits = [
                'record' => $this->waitsOnSecond(fn () => ExampleGuestSource::anonymize($this->guest)),
                'account' => $this->waitsOnSecond(fn () => DB::table('users')->where('id', $this->owner->id)->lockForUpdate()->value('id')),
                'notices' => $this->waitsOnSecond(static fn () => DB::table('site_notifications')->lockForUpdate()->pluck('id')),
            ];

            return $ids;
        };

        $check->afterStoring([$this->guest]);

        $this->assertSame(['record' => true, 'account' => false, 'notices' => false], $waits);
        $this->assertFalse($this->waitsOnSecond(fn () => ExampleGuestSource::anonymize($this->guest)), 'It is let go afterwards.');
    }

    private function notices(): int
    {
        return DB::table('site_notification_people')->where('reference', $this->guest->value())->count();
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
