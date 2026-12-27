<?php

declare(strict_types=1);

namespace Tests\Integration\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Database\RunsMigrationFiles;
use Tests\TestCase;

/**
 * What never expires is stored as expiring in ten years, which stopped fitting in the integer column
 * of PostgreSQL in January 2028 (core#1358).
 */
final class WidenCacheExpirationTest extends TestCase
{
    use RefreshDatabase;
    use RunsMigrationFiles;

    private const int LAST_INTEGER = 2_147_483_647;

    public function test_something_that_never_expires_can_be_stored_after_january_2028(): void
    {
        $this->travelTo('2028-02-01 12:00:00');
        $cache = Cache::store('database');

        $cache->forever('kept', 'value');

        $this->assertSame('value', $cache->get('kept'));
        $this->assertGreaterThan(self::LAST_INTEGER, (int) DB::table('cache')->value('expiration'));
    }

    #[DataProvider('tables')]
    public function test_down_and_up_keep_the_rows_that_fit(string $table, string $column, string $migration): void
    {
        DB::table($table)->insert([
            ['key' => 'fits', $column => 'x', 'expiration' => self::LAST_INTEGER],
            ['key' => 'too-late', $column => 'x', 'expiration' => self::LAST_INTEGER + 1],
        ]);

        $this->runMigrationFile(database_path($migration), 'down');
        $this->assertFalse(Schema::hasIndex($table, ['expiration']));
        $this->assertSame(['fits'], DB::table($table)->pluck('key')->all());

        $this->runMigrationFile(database_path($migration));
        $this->assertTrue(Schema::hasIndex($table, ['expiration']));
        $this->assertTrue(Schema::hasIndex($table, ['key'], 'primary'));
        $this->assertSame([['key' => 'fits', $column => 'x', 'expiration' => self::LAST_INTEGER]], DB::table($table)->get()->map(static fn (object $row): array => (array) $row)->all());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function tables(): iterable
    {
        yield 'cache' => ['cache', 'value', 'migrations/2026_12_27_100001_widen_cache_expiration.php'];
        yield 'locks' => ['cache_locks', 'owner', 'migrations/2026_12_27_100002_widen_cache_locks_expiration.php'];
    }
}
