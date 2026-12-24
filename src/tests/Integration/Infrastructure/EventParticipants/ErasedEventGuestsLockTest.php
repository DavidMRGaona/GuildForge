<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\EventParticipants;

use App\Application\EventParticipants\DTOs\ErasedEventGuestDTO;
use App\Application\EventParticipants\Services\ErasedEventGuestsInterface;
use App\Application\EventParticipants\Services\EventParticipantSourceRegistryInterface;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Two modules that erase the same guest of an event at once (core#1281): the second waits for the
 * first, or each would see the other's registration and nobody would count the person. Seen from a
 * second connection, on PostgreSQL only: SQLite has no row locks. The event is committed, so both
 * see it, and deleted at the end.
 */
final class ErasedEventGuestsLockTest extends TestCase
{
    use RefreshDatabase;

    private const string SECOND = 'erased_event_guests_lock';

    /** @var list<string> */
    protected array $connectionsToTransact = [];

    private ?EventModel $event = null;

    protected function setUp(): void
    {
        // Before the application boots, as PersonalDataErasureLockTest explains
        $connection = getenv('DB_CONNECTION') ?: ($_ENV['DB_CONNECTION'] ?? '');
        if ($connection !== 'pgsql') {
            $this->markTestSkipped('Row locks need PostgreSQL');
        }

        parent::setUp();

        config(['database.connections.'.self::SECOND => config('database.connections.'.config('database.default'))]);
        $this->event = EventModel::factory()->create();
        DB::connection(self::SECOND)->statement("SET lock_timeout = '300ms'");
    }

    protected function tearDown(): void
    {
        if ($this->app !== null) {
            $this->event?->delete();
            DB::purge(self::SECOND);
        }

        parent::tearDown();
    }

    public function test_an_erasure_in_an_event_waits_for_the_one_under_way(): void
    {
        DB::beginTransaction();
        $this->ask();
        $waits = $this->secondIsRefused();
        DB::commit();

        $this->assertTrue($waits);
        $this->assertFalse($this->secondIsRefused(), 'It goes on once the first one is over.');
    }

    public function test_an_erasure_that_cannot_hold_the_event_goes_on_comparing_only_its_own(): void
    {
        DB::beginTransaction();
        $this->ask();
        $counted = $this->onSecond(function (): array {
            DB::table('events')->where('id', (string) Str::uuid7())->update(['title' => 'Before']);
            $counted = $this->ask();
            DB::table('events')->where('id', (string) Str::uuid7())->update(['title' => 'After']);

            return $counted;
        });
        DB::commit();

        $this->assertSame(['2'], $counted);
    }

    public function test_the_event_stays_held_when_its_participants_cannot_be_read(): void
    {
        $registry = $this->app->make(EventParticipantSourceRegistryInterface::class);
        $registry->markUnreadable('game-tables');

        DB::beginTransaction();
        $this->ask();
        $waits = $this->secondIsRefused();
        DB::commit();

        $this->assertTrue($waits);
    }

    /**
     * @return list<string>
     */
    private function ask(): array
    {
        return $this->app->make(ErasedEventGuestsInterface::class)->countedAlready([
            new ErasedEventGuestDTO('1', (string) $this->event?->id, 'ana@example.test'),
            new ErasedEventGuestDTO('2', (string) $this->event?->id, 'ana@example.test'),
        ]);
    }

    /** Whether somebody else holds the event, as another erasure would find it */
    private function secondIsRefused(): bool
    {
        return $this->onSecond(function (): bool {
            try {
                DB::transaction(fn () => DB::table('events')->where('id', $this->event?->id)->lock('for no key update')->value('id'));

                return false;
            } catch (QueryException $exception) {
                // 55P03: lock_not_available
                $this->assertSame('55P03', $exception->getCode());

                return true;
            }
        }, inTransaction: false);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function onSecond(Closure $work, bool $inTransaction = true): mixed
    {
        $first = DB::getDefaultConnection();
        DB::setDefaultConnection(self::SECOND);

        try {
            return $inTransaction ? DB::transaction($work) : $work();
        } finally {
            DB::setDefaultConnection($first);
        }
    }
}
