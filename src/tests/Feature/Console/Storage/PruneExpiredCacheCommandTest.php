<?php

declare(strict_types=1);

namespace Tests\Feature\Console\Storage;

use App\Infrastructure\Cache\ExpiredCachePruner;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * What expired in the database cache goes every day, instead of staying until somebody asks for the
 * same key again (core#1170). The tests' own cache is in memory, so every case is also the one of a
 * site that moved to another store and left rows behind.
 */
final class PruneExpiredCacheCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Expiries are whole seconds, and some of these fall on the very limit
        $this->freezeSecond();
    }

    public function test_it_deletes_what_expired_and_nothing_else(): void
    {
        $cache = Cache::store('database');
        $cache->put('short', 'x', 60);
        $cache->put('long', 'x', 3600);
        $cache->forever('forever', 'x');

        $this->travel(60)->seconds();
        $this->prune();

        $this->assertSame(['forever', 'long'], $this->keysOf('cache'));
        $this->assertSame('x', $cache->get('long'));
        $this->assertSame('x', $cache->get('forever'));
    }

    public function test_it_deletes_expired_locks_and_keeps_the_ones_held(): void
    {
        $this->insertLock('dead', now()->getTimestamp());
        $this->insertLock('held', now()->addSecond()->getTimestamp());

        $this->prune();

        $this->assertSame(['held'], $this->keysOf('cache_locks'));
    }

    public function test_it_goes_on_past_one_batch(): void
    {
        $rows = [];
        foreach (range(1, ExpiredCachePruner::BATCH * 2 + 1) as $number) {
            $rows[] = ['key' => "old-{$number}", 'value' => 'x', 'expiration' => now()->subMinutes(5)->getTimestamp()];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('cache')->insert($chunk);
        }

        $this->prune();

        $this->assertSame([], $this->keysOf('cache'));
    }

    public function test_it_follows_the_tables_of_every_database_store(): void
    {
        foreach (['other_cache', 'other_locks'] as $name) {
            Schema::create($name, static function (Blueprint $table): void {
                $table->string('key')->primary();
                $table->bigInteger('expiration');
            });
            DB::table($name)->insert(['key' => 'old', 'expiration' => now()->subMinute()->getTimestamp()]);
        }
        config(['cache.stores.other' => ['driver' => 'database', 'connection' => null, 'table' => 'other_cache', 'lock_table' => 'other_locks']]);
        $this->insertLock('dead', now()->subMinute()->getTimestamp());

        $this->prune();

        $this->assertSame([], $this->keysOf('other_cache'));
        $this->assertSame([], $this->keysOf('other_locks'));
        $this->assertSame([], $this->keysOf('cache_locks'));
    }

    public function test_a_store_without_its_tables_is_nothing_to_clean(): void
    {
        config(['cache.stores.database.table' => 'never_created', 'cache.stores.database.lock_table' => 'never_created_either']);

        $this->prune();
    }

    public function test_a_table_that_cannot_be_cleaned_is_logged_and_does_not_stop_the_others(): void
    {
        config(['cache.stores' => [
            'broken' => ['driver' => 'database', 'connection' => 'not_configured', 'table' => 'cache'],
            'database' => config('cache.stores.database'),
        ]]);
        DB::table('cache')->insert(['key' => 'old', 'value' => 'x', 'expiration' => now()->subMinute()->getTimestamp()]);
        $log = Log::spy();

        $this->assertSame(1, Artisan::call('cache:prune-expired'));

        $this->assertSame([], $this->keysOf('cache'));
        $log->shouldHaveReceived('error')
            ->withArgs(static fn (string $message, array $context): bool => array_keys($context) === ['table', 'exception'] && $context['table'] === 'cache')
            ->once();
    }

    private function prune(): void
    {
        $this->assertSame(0, Artisan::call('cache:prune-expired'), Artisan::output());
    }

    private function insertLock(string $key, int $expiration): void
    {
        DB::table('cache_locks')->insert(['key' => $key, 'owner' => 'somebody', 'expiration' => $expiration]);
    }

    /**
     * @return list<string> Without the prefix of the site
     */
    private function keysOf(string $table): array
    {
        $prefix = (string) config('cache.prefix');

        return array_values(DB::table($table)->orderBy('key')->pluck('key')
            ->map(static fn (mixed $key): string => str_replace($prefix, '', (string) $key))
            ->all());
    }
}
