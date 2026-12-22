<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\PersonalData;

use App\Domain\Mail\Repositories\MailDigestItemRepositoryInterface;
use App\Domain\PersonalData\ValueObjects\PersonReference;
use App\Domain\SiteNotifications\Repositories\SiteNotificationRepositoryInterface;
use App\Domain\SiteNotifications\ValueObjects\SiteNotice;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\AccountRowLock;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A notice that names an account, delivered while that account is being erased (core#1152): it waits
 * for the erasure instead of being stored behind its back. Seen from a second connection, on
 * PostgreSQL only: SQLite has no row locks. The rows are committed, so both see them, and deleted
 * at the end.
 */
final class NoticeDeliveryLockTest extends TestCase
{
    use RefreshDatabase;

    private const string SECOND = 'notice_delivery_lock';

    /** @var list<string> */
    protected array $connectionsToTransact = [];

    /** @var list<UserModel> */
    private array $users = [];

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

        $this->handlesBefore = array_values(DB::table('user_profile_handles')->pluck('handle_hash')->map(static fn (mixed $hash): string => (string) $hash)->all());
        config(['database.connections.'.self::SECOND => config('database.connections.'.config('database.default'))]);
        $this->users = [UserModel::factory()->create(), UserModel::factory()->create()];
        DB::connection(self::SECOND)->statement("SET lock_timeout = '300ms'");
    }

    protected function tearDown(): void
    {
        if ($this->app === null) {
            parent::tearDown();

            return;
        }

        foreach ($this->users as $user) {
            $user->forceDelete();
        }
        // Address history outlives accounts on purpose; this test's own rows go, so later tests start clean
        DB::table('user_profile_handles')->whereNotIn('handle_hash', $this->handlesBefore)->delete();
        DB::purge(self::SECOND);

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{Closure(UserId, PersonReference...): void, string}>
     */
    public static function deliveries(): iterable
    {
        yield 'a notice' => [static function (UserId $owner, PersonReference ...$people): void {
            app(SiteNotificationRepositoryInterface::class)->deliver($owner, new SiteNotice(category: 'example.replies', title: 'Ana gana', url: '/', namedPeople: array_values($people)));
        }, 'site_notifications'];
        yield 'a line of the digest' => [static function (UserId $owner, PersonReference ...$people): void {
            app(MailDigestItemRepositoryInterface::class)->add($owner, 'example.replies', 'Ana gana', null, null, null, null, array_values($people));
        }, 'user_mail_digest_items'];
    }

    /**
     * @param  Closure(UserId, PersonReference...): void  $deliver
     */
    #[DataProvider('deliveries')]
    public function test_a_delivery_waits_for_the_erasure_of_whom_it_names(Closure $deliver, string $table): void
    {
        [$owner, $ana] = $this->users;
        $ownerId = UserId::fromString((string) $owner->id);
        $person = PersonReference::account((string) $ana->id);

        // The erasure under way, on this connection; the delivery comes from the other one
        DB::beginTransaction();
        AccountRowLock::hold((string) $ana->id);
        $this->assertTrue($this->waitsOnSecond(static fn () => $deliver($ownerId, $person)));
        $this->assertFalse($this->waitsOnSecond(static fn () => $deliver($ownerId)), 'One that does not name them goes on.');
        DB::table('users')->where('id', $ana->id)->update(['anonymized_at' => now()]);
        DB::commit();

        $this->assertFalse($this->waitsOnSecond(static fn () => $deliver($ownerId, $person)));
        $this->assertSame(1, DB::table($table)->where('user_id', $owner->id)->count(), 'Only the one that names nobody.');
    }

    /**
     * @param  Closure(UserId, PersonReference...): void  $deliver
     */
    #[DataProvider('deliveries')]
    public function test_an_erasure_waits_for_a_delivery_that_names_the_account(Closure $deliver, string $table): void
    {
        [$owner, $ana] = $this->users;
        $person = PersonReference::account((string) $ana->id);

        DB::beginTransaction();
        $deliver(UserId::fromString((string) $owner->id), $person);
        $waits = $this->waitsOnSecond(static fn () => DB::transaction(static fn () => AccountRowLock::hold((string) $ana->id)));
        DB::commit();

        $this->assertTrue($waits, 'It would look for the notice before it is there.');
        $this->assertSame(1, DB::table($table)->where('user_id', $owner->id)->count());
    }

    /**
     * Runs it on the second connection; whether it had to wait for a row somebody else holds.
     *
     * @param  Closure(): mixed  $work
     */
    private function waitsOnSecond(Closure $work): bool
    {
        $first = DB::getDefaultConnection();
        DB::setDefaultConnection(self::SECOND);

        try {
            $work();
        } catch (QueryException $exception) {
            $this->assertSame('55P03', $exception->getCode(), 'Expected a lock timeout');

            return true;
        } finally {
            DB::setDefaultConnection($first);
        }

        return false;
    }
}
