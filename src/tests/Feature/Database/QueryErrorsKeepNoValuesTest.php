<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Infrastructure\Database\DiscreetPostgresConnection;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\SystemErrors\SystemErrorDatabase;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use Tests\Support\Database\JobWithFailingQuery;
use Tests\Support\SystemErrors\InteractsWithSystemErrors;
use Tests\TestCase;

/**
 * A query that fails is told without the values it was writing (core#1291): neither the log nor
 * `failed_jobs` is reached by the erasure of personal data. PostgreSQL repeats them in its own answer.
 */
final class QueryErrorsKeepNoValuesTest extends TestCase
{
    use InteractsWithSystemErrors;
    use RefreshDatabase;

    private const string EMAIL = JobWithFailingQuery::EMAIL;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearSystemErrors();
    }

    public function test_every_connection_leaves_the_values_out_of_the_query(): void
    {
        $connections = config('database.connections');
        $this->assertIsArray($connections);

        foreach ($connections as $name => $connection) {
            $this->assertIsArray($connection);
            $this->assertTrue($connection['mask_bindings_in_exception_messages'] ?? null, (string) $name);
        }
    }

    public function test_the_log_keeps_what_helps_and_no_value(): void
    {
        $exception = $this->failureOf(JobWithFailingQuery::fail(...));

        $log = $this->loggedBy(static fn () => report($exception));

        $this->assertStringContainsString(QueryException::class, $log);
        $this->assertStringContainsString('insert into "users"', $log);
        $this->assertStringContainsString('(?, ?, ?)', $log);
        $this->assertStringContainsString('Connection.php:', $log);
        $this->assertKeepsNoValue($log);
    }

    public function test_neither_the_cause_nor_its_details_keep_a_value(): void
    {
        $this->needsPostgres();

        $exception = $this->failureOf(JobWithFailingQuery::fail(...));
        $cause = $exception->getPrevious();

        $this->assertInstanceOf(PDOException::class, $cause);
        $this->assertSame('23502', $exception->getCode());
        $this->assertStringContainsString('SQLSTATE[23502]', $cause->getMessage());
        $this->assertStringContainsString('null value in column "id"', $exception->getMessage());
        // The JSON is what the log of Elasticsearch keeps: the public properties
        $this->assertKeepsNoValue($exception.json_encode([$exception, $cause, $exception->errorInfo, $cause->errorInfo]));
    }

    public function test_a_repeated_address_still_tells_which_column_it_was(): void
    {
        UserModel::factory()->create(['email' => self::EMAIL]);

        $exception = $this->failureOf(static fn () => DB::transaction(
            static fn () => UserModel::factory()->create(['email' => self::EMAIL]),
        ));

        $this->assertInstanceOf(UniqueConstraintViolationException::class, $exception);
        $this->assertSame(['email'], $exception->columns);
        $this->assertKeepsNoValue($exception.json_encode([$exception, $exception->getPrevious()]));
    }

    public function test_a_value_of_another_type_is_not_repeated(): void
    {
        $this->needsPostgres();

        $exception = $this->failureOf(static fn () => DB::transaction(
            static fn () => DB::table('users')->where('id', self::EMAIL)->get(),
        ));

        $this->assertStringContainsString('invalid input syntax for type uuid: …', $exception->getMessage());
        $this->assertKeepsNoValue((string) $exception);
    }

    public function test_a_failed_job_keeps_no_value(): void
    {
        config(['queue.default' => 'database']);
        dispatch(new JobWithFailingQuery);

        Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);

        $kept = DB::table('failed_jobs')->sole()->exception;
        $this->assertIsString($kept);
        $this->assertStringContainsString(QueryException::class, $kept);
        $this->assertStringContainsString('insert into "users"', $kept);
        $this->assertKeepsNoValue($kept);
    }

    public function test_the_errors_of_two_queries_are_still_told_apart_by_where_they_were_made(): void
    {
        $line = __LINE__ + 2;
        foreach ([1, 2] as $ignored) {
            report($this->failureOf(static fn () => DB::transaction(static fn () => DB::table('missing_one')->get())));
        }
        report($this->failureOf(static fn () => DB::transaction(static fn () => DB::table('missing_two')->get())));

        $rows = collect($this->recordedSystemErrors())->sortBy('line')->values();

        $this->assertSame([$line, $line + 2], $rows->pluck('line')->map(intval(...))->all());
        $this->assertSame([2, 1], $rows->pluck('occurrences')->map(intval(...))->all());
        $this->assertSame(['tests/Feature/Database/QueryErrorsKeepNoValuesTest.php'], $rows->pluck('file')->unique()->all());
    }

    public function test_the_connection_of_the_server_errors_is_one_of_these_too(): void
    {
        $this->needsPostgres();

        $this->assertInstanceOf(DiscreetPostgresConnection::class, DB::connection());

        $errors = $this->app->make(SystemErrorDatabase::class);
        $this->assertInstanceOf(DiscreetPostgresConnection::class, $errors->connection());
        $errors->release();
    }

    public function test_a_lost_connection_is_still_recognised_and_opened_again(): void
    {
        $this->needsPostgres();
        config(['database.connections.lost' => config('database.connections.pgsql')]);
        $lost = DB::connection('lost');
        $pid = $lost->scalar('select pg_backend_pid()');
        DB::select('select pg_terminate_backend(?)', [$pid]);

        try {
            $this->assertNotSame($pid, $lost->scalar('select pg_backend_pid()'));
        } finally {
            DB::purge('lost');
        }
    }

    private function needsPostgres(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('What PostgreSQL answers needs PostgreSQL');
        }
    }

    /**
     * @param  Closure(): mixed  $query
     */
    private function failureOf(Closure $query): QueryException
    {
        try {
            $query();
        } catch (QueryException $exception) {
            return $exception;
        }

        $this->fail('The query did not fail');
    }

    /**
     * What a real log file ends up with: its formatter writes the causes too.
     *
     * @param  Closure(): mixed  $work
     */
    private function loggedBy(Closure $work): string
    {
        $file = tempnam(sys_get_temp_dir(), 'query-errors-');
        $this->assertIsString($file);
        config(['logging.default' => 'of_the_test', 'logging.channels.of_the_test' => ['driver' => 'single', 'path' => $file]]);
        Log::setDefaultDriver('of_the_test');

        try {
            $work();

            // The context is JSON, with its backslashes and quotes escaped
            return stripslashes((string) file_get_contents($file));
        } finally {
            unlink($file);
        }
    }

    private function assertKeepsNoValue(string $text): void
    {
        $this->assertStringNotContainsStringIgnoringCase('jane', $text);
        $this->assertStringNotContainsString('example.test', $text);
    }
}
