<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\SystemErrors;

use App\Infrastructure\SystemErrors\SystemErrorDatabase;
use PDO;
use Tests\TestCase;

/**
 * The errors' own connection (core#955) is a copy of the default one with short waits, so a database
 * that does not answer never holds a request for long.
 */
final class SystemErrorDatabaseTest extends TestCase
{
    public function test_a_copy_of_a_server_connection_has_a_short_connect_timeout(): void
    {
        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql.options' => [PDO::ATTR_PERSISTENT => false],
        ]);
        config(['database.connections.'.SystemErrorDatabase::CONNECTION => null]);

        $database = new SystemErrorDatabase($this->app->make('db'), $this->app->make('config'));

        $this->assertSame(SystemErrorDatabase::CONNECTION, $database->name());
        $copy = config('database.connections.'.SystemErrorDatabase::CONNECTION);
        $this->assertIsArray($copy);
        $this->assertSame('pgsql', $copy['driver']);
        $this->assertSame(config('database.connections.pgsql.host'), $copy['host']);
        $this->assertSame([PDO::ATTR_PERSISTENT => false, PDO::ATTR_TIMEOUT => SystemErrorDatabase::CONNECT_TIMEOUT], $copy['options']);
    }

    public function test_a_copy_of_an_sqlite_file_has_a_short_busy_timeout(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => '/tmp/some.sqlite',
            'database.connections.'.SystemErrorDatabase::CONNECTION => null,
        ]);

        $database = new SystemErrorDatabase($this->app->make('db'), $this->app->make('config'));

        $this->assertTrue($database->isOwn());
        $this->assertSame(SystemErrorDatabase::BUSY_TIMEOUT_MS, config('database.connections.'.SystemErrorDatabase::CONNECTION.'.busy_timeout'));
    }

    public function test_an_in_memory_database_is_shared_with_the_request(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.'.SystemErrorDatabase::CONNECTION => null,
        ]);

        $database = new SystemErrorDatabase($this->app->make('db'), $this->app->make('config'));

        $this->assertFalse($database->isOwn());
        $this->assertSame('sqlite', $database->name());
    }
}
