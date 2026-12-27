<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Cache;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The daily cleaning of the cache never waits for a page, nor takes a row from it (core#1170): a page
 * writes to the cache inside its own transactions, and two that hold rows and wait for each other end
 * with one of them undone. Seen from a second connection, on PostgreSQL only: SQLite has no row locks.
 * The rows are committed, so both see them, and deleted at the end.
 */
final class ExpiredCacheLockTest extends TestCase
{
    use RefreshDatabase;

    private const string PAGE = 'expired_cache_page';

    private const array KEYS = ['expired-cache-a', 'expired-cache-b', 'expired-cache-c'];

    /** @var list<string> */
    protected array $connectionsToTransact = [];

    protected function setUp(): void
    {
        // Before the application boots, as PersonalDataErasureLockTest explains
        $connection = getenv('DB_CONNECTION') ?: ($_ENV['DB_CONNECTION'] ?? '');
        if ($connection !== 'pgsql') {
            $this->markTestSkipped('Row locks need PostgreSQL');
        }

        parent::setUp();

        config(['database.connections.'.self::PAGE => config('database.connections.'.config('database.default'))]);
        foreach (['cache' => 'value', 'cache_locks' => 'owner'] as $table => $column) {
            foreach (self::KEYS as $key) {
                DB::table($table)->insert(['key' => $key, $column => 'x', 'expiration' => now()->subMinute()->getTimestamp()]);
            }
        }
        // Waiting is the failure, so it shows at once
        DB::statement("SET lock_timeout = '300ms'");
    }

    protected function tearDown(): void
    {
        if ($this->app === null) {
            parent::tearDown();

            return;
        }

        DB::purge(self::PAGE);
        DB::statement('RESET lock_timeout');
        foreach (['cache', 'cache_locks'] as $table) {
            DB::table($table)->whereIn('key', self::KEYS)->delete();
        }

        parent::tearDown();
    }

    public function test_it_leaves_a_row_a_page_is_renewing_and_goes_on_with_the_rest(): void
    {
        $page = DB::connection(self::PAGE);
        $page->beginTransaction();
        foreach (['cache', 'cache_locks'] as $table) {
            $page->table($table)->where('key', self::KEYS[1])->update(['expiration' => now()->addHour()->getTimestamp()]);
        }

        $this->assertSame(0, Artisan::call('cache:prune-expired'), Artisan::output());
        $page->commit();

        foreach (['cache', 'cache_locks'] as $table) {
            $this->assertSame([self::KEYS[1]], DB::table($table)->whereIn('key', self::KEYS)->pluck('key')->all(), $table);
        }
    }
}
