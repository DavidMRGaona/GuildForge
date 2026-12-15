<?php

declare(strict_types=1);

namespace Tests\Support\SystemErrors;

use App\Infrastructure\SystemErrors\SystemErrorDatabase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Database\RunsMigrationFiles;

/**
 * Server errors in tests (core#955). The recorder writes through a connection of its own, which on
 * PostgreSQL commits outside the test's transaction: rows stay from one test to the next, so a test
 * that reads the table empties it first and last (clearSystemErrors()).
 *
 * useOwnSystemErrorsDatabase() points that connection at an SQLite file of the test's own, with the
 * table, whatever the run's database: what a rolled back transaction of the default connection does
 * can be seen there, on SQLite (whose in-memory database is shared otherwise) and PostgreSQL alike.
 */
trait InteractsWithSystemErrors
{
    use RunsMigrationFiles;

    private ?string $systemErrorsFile = null;

    protected function useOwnSystemErrorsDatabase(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'system-errors-');
        $this->assertIsString($file);
        $this->systemErrorsFile = $file;

        config(['database.connections.'.SystemErrorDatabase::CONNECTION => [
            'driver' => 'sqlite',
            'database' => $file,
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]]);

        $default = DB::getDefaultConnection();
        DB::setDefaultConnection(SystemErrorDatabase::CONNECTION);
        try {
            $this->runMigrationFile(database_path('migrations/2026_12_18_100001_create_system_errors_table.php'));
        } finally {
            DB::setDefaultConnection($default);
            DB::purge(SystemErrorDatabase::CONNECTION);
        }

        $this->beforeApplicationDestroyed(function (): void {
            DB::purge(SystemErrorDatabase::CONNECTION);
            if ($this->systemErrorsFile !== null && is_file($this->systemErrorsFile)) {
                unlink($this->systemErrorsFile);
            }
        });
    }

    /**
     * Rows as the recorder's connection sees them, released afterwards.
     *
     * @return list<array<array-key, mixed>>
     */
    protected function recordedSystemErrors(): array
    {
        $database = app(SystemErrorDatabase::class);

        try {
            return array_values(array_map(
                static fn (object $row): array => (array) $row,
                $database->connection()->table('system_errors')->orderBy('first_seen_at')->get()->all(),
            ));
        } finally {
            $database->release();
        }
    }

    protected function clearSystemErrors(): void
    {
        $database = app(SystemErrorDatabase::class);
        $database->connection()->table('system_errors')->delete();
        $database->release();

        // Rows written apart (PostgreSQL) outlive the test's transaction; an in-memory database is
        // the test's own and is gone by now. A test may have pointed the connection elsewhere
        $this->beforeApplicationDestroyed(function (): void {
            $database = app(SystemErrorDatabase::class);
            if (! $database->isOwn()) {
                return;
            }

            try {
                $database->connection()->table('system_errors')->delete();
            } catch (QueryException) {
                // Pointed at a database the test made unreachable on purpose
            } finally {
                $database->release();
            }
        });
    }
}
