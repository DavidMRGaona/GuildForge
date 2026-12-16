<?php

declare(strict_types=1);

namespace Tests\Feature\SystemErrors;

use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Application\SystemErrors\Services\SystemErrorRecorderInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\SystemErrors\Enums\SystemErrorNotice;
use App\Domain\SystemErrors\Enums\SystemErrorStatus;
use App\Infrastructure\Persistence\Eloquent\Models\SystemErrorModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\SystemErrors\SystemErrorContext;
use App\Infrastructure\SystemErrors\SystemErrorDatabase;
use App\Infrastructure\SystemErrors\SystemErrorPause;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\SystemErrors\FailingJob;
use Tests\Support\SystemErrors\InteractsWithSystemErrors;
use Tests\TestCase;

/**
 * Server errors are kept grouped by fingerprint, through a connection of their own (core#955): never
 * the message, never inside the request's transaction, never more than once per failed job.
 */
final class SystemErrorRecordingTest extends TestCase
{
    use InteractsWithSystemErrors;
    use RefreshDatabase;

    private const string SECRET = 'secret@example.com with token abc123';

    protected function setUp(): void
    {
        parent::setUp();

        $this->clearSystemErrors();

        Route::middleware('web')->group(static function (): void {
            Route::get('/_test/errors/fail', static function (): never {
                throw new RuntimeException('failed for '.self::SECRET);
            })->name('test.errors.fail');
            Route::get('/_test/errors/validation', static function (): never {
                throw ValidationException::withMessages(['name' => 'Wrong']);
            });
            Route::get('/_test/errors/missing', static function (): never {
                abort(404);
            });
            Route::get('/_test/errors/forbidden', static function (): never {
                throw new AuthorizationException;
            });
            Route::get('/_test/errors/guest', static function (): never {
                throw new AuthenticationException;
            });
            Route::get('/_test/errors/token', static function (): never {
                throw new TokenMismatchException;
            });
            Route::get('/_test/errors/model', static function (): never {
                throw (new ModelNotFoundException)->setModel(UserModel::class);
            });
            Route::get('/_test/errors/rolled-back', static function (): never {
                DB::transaction(static function (): never {
                    UserModel::query()->update(['name' => 'Changed']);

                    throw new RuntimeException('failed inside a transaction');
                });
            })->name('test.errors.rolled-back');
        });
    }

    public function test_a_failing_request_is_kept_once_per_fingerprint_without_its_message(): void
    {
        $this->get('/_test/errors/fail')->assertServerError();
        $this->get('/_test/errors/fail')->assertServerError();

        $rows = $this->recordedSystemErrors();
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame(RuntimeException::class, $row['exception_class']);
        $this->assertSame('tests/Feature/SystemErrors/SystemErrorRecordingTest.php', $row['file']);
        $this->assertSame('core', $row['module']);
        $this->assertSame(SystemErrorContext::ROUTE, $row['context_type']);
        $this->assertSame('test.errors.fail', $row['context']);
        $this->assertSame(2, (int) $row['occurrences']);
        $this->assertSame(SystemErrorStatus::Open->value, $row['status']);
        $this->assertSame(SystemErrorNotice::New->value, $row['pending_notice']);
        $this->assertSame(64, strlen((string) $row['fingerprint']));
        $this->assertStringNotContainsString('secret', (string) json_encode($rows));
        $this->assertStringNotContainsString('abc123', (string) json_encode($rows));
    }

    public function test_what_the_handler_does_not_log_is_not_an_error(): void
    {
        $this->get('/_test/errors/validation')->assertRedirect();
        $this->get('/_test/errors/missing')->assertNotFound();
        $this->get('/_test/errors/forbidden')->assertForbidden();
        $this->getJson('/_test/errors/guest')->assertUnauthorized();
        $this->get('/_test/errors/token')->assertStatus(419);
        $this->get('/_test/errors/model')->assertNotFound();

        $this->assertSame([], $this->recordedSystemErrors());
    }

    public function test_the_same_exception_reported_twice_counts_once(): void
    {
        $exception = new RuntimeException('caught, reported and thrown again');

        report($exception);
        report($exception);

        $this->assertSame(1, (int) $this->recordedSystemErrors()[0]['occurrences']);
    }

    public function test_an_error_that_rolls_its_transaction_back_is_still_kept(): void
    {
        $this->useOwnSystemErrorsDatabase();
        $user = UserModel::factory()->create(['name' => 'Original']);

        $this->get('/_test/errors/rolled-back')->assertServerError();

        $this->assertSame('Original', $user->fresh()?->name);
        $rows = $this->recordedSystemErrors();
        $this->assertCount(1, $rows);
        $this->assertSame('test.errors.rolled-back', $rows[0]['context']);
    }

    public function test_a_report_inside_a_transaction_later_rolled_back_is_still_kept(): void
    {
        $this->useOwnSystemErrorsDatabase();

        DB::beginTransaction();
        report(new RuntimeException('reported by hand'));
        DB::rollBack();

        $this->assertCount(1, $this->recordedSystemErrors());
    }

    #[DataProvider('impersonationModes')]
    public function test_an_error_while_impersonating_is_kept_without_the_account(ImpersonationMode $mode): void
    {
        $this->useOwnSystemErrorsDatabase();
        $admin = UserModel::factory()->admin()->create();
        $member = UserModel::factory()->create();
        $this->actingAs($admin);
        $this->app->make(ImpersonationServiceInterface::class)->start($admin, $member, $mode);

        $this->get('/_test/errors/fail')->assertServerError();

        $rows = $this->recordedSystemErrors();
        $this->assertCount(1, $rows);
        $encoded = (string) json_encode($rows);
        $this->assertStringNotContainsString((string) $admin->id, $encoded);
        $this->assertStringNotContainsString((string) $member->id, $encoded);
    }

    /**
     * @return array<string, array{ImpersonationMode}>
     */
    public static function impersonationModes(): array
    {
        return [
            'read only' => [ImpersonationMode::ReadOnly],
            'simulate' => [ImpersonationMode::Simulate],
        ];
    }

    public function test_a_database_that_cannot_be_written_throws_nothing_and_logs_no_message(): void
    {
        config(['database.connections.'.SystemErrorDatabase::CONNECTION => [
            'driver' => 'sqlite',
            'database' => '/nonexistent/dir/system-errors.sqlite',
        ]]);
        // The default cache store is the database: the pause must never go through it
        config(['cache.default' => 'database']);
        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $warnings = [];
        Log::listen(static function ($message) use (&$warnings): void {
            $warnings[] = $message;
        });

        $recorder = $this->app->make(SystemErrorRecorderInterface::class);
        $recorder->reported(new RuntimeException('failed for '.self::SECRET));
        // Paused: the next ones do not try again for a while, so a database that does not answer
        // costs one connect timeout, not one per failing request
        $recorder->reported(new RuntimeException('another one'));

        $this->assertCount(1, $warnings);
        $this->assertTrue($this->app->make(SystemErrorPause::class)->isPaused());
        $this->assertSame([], array_values(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'cache'))));
        $this->assertSame('A server error could not be recorded.', $warnings[0]->message);
        $this->assertStringNotContainsString('secret', (string) json_encode($warnings[0]->context));
    }

    public function test_a_failed_job_counts_once_not_once_per_report(): void
    {
        try {
            dispatch(new FailingJob);
        } catch (RuntimeException $exception) {
            // The sync queue throws it again, and the request would report it: left out
            report($exception);
        }

        $rows = $this->recordedSystemErrors();
        $this->assertCount(1, $rows);
        $this->assertSame(1, (int) $rows[0]['occurrences']);
        $this->assertSame(SystemErrorContext::JOB, $rows[0]['context_type']);
        $this->assertSame(FailingJob::class, $rows[0]['context']);
        $this->assertSame('tests/Support/SystemErrors/FailingJob.php', $rows[0]['file']);
        $this->assertStringNotContainsString('secret', (string) json_encode($rows));
    }

    public function test_a_job_retried_by_the_worker_counts_once_when_it_fails_for_good(): void
    {
        config(['queue.default' => 'database', 'queue.failed.driver' => 'database-uuids', 'queue.failed.database' => config('database.default')]);
        dispatch((new FailingJob)->onConnection('database'));

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->artisanCommand('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 3, '--backoff' => 0, '--sleep' => 0])
                ->assertExitCode(0);
            $rows = $this->recordedSystemErrors();
            // Nothing while it is still retried; once when the third attempt fails it for good
            $this->assertCount($attempt < 3 ? 0 : 1, $rows, 'attempt '.$attempt);
        }

        $this->assertSame(1, (int) $rows[0]['occurrences']);
        $this->assertSame(FailingJob::class, $rows[0]['context']);
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    public function test_a_job_that_failed_leaves_no_job_behind_for_later_errors(): void
    {
        try {
            dispatch(new FailingJob);
        } catch (RuntimeException) {
            // The sync queue throws it again
        }

        report(new LogicException('after the job'));

        $contexts = [];
        foreach ($this->recordedSystemErrors() as $row) {
            $contexts[(string) $row['exception_class']] = $row['context_type'];
        }
        $this->assertSame([RuntimeException::class => SystemErrorContext::JOB, LogicException::class => null], $contexts);
    }

    public function test_the_workers_report_of_a_failed_attempt_is_left_out(): void
    {
        $exception = new RuntimeException('attempt failed');
        $job = $this->createStub(Job::class);
        event(new JobExceptionOccurred('redis', $job, $exception));

        report($exception);
        report(new RuntimeException('another one, reported by hand'));

        $rows = $this->recordedSystemErrors();
        $this->assertCount(1, $rows);
    }

    public function test_a_resolved_error_that_happens_again_opens_and_waits_for_its_notice(): void
    {
        $this->get('/_test/errors/fail')->assertServerError();
        SystemErrorModel::query()->update(['status' => SystemErrorStatus::Resolved->value, 'pending_notice' => null]);

        $this->get('/_test/errors/fail')->assertServerError();

        $row = $this->recordedSystemErrors()[0];
        $this->assertSame(SystemErrorStatus::Open->value, $row['status']);
        $this->assertSame(SystemErrorNotice::Returned->value, $row['pending_notice']);
        $this->assertSame(2, (int) $row['occurrences']);
        $this->assertSame(2, (int) $row['summarized_occurrences']);
        $this->assertNotNull($row['status_changed_at']);
    }

    public function test_an_ignored_error_only_counts(): void
    {
        $this->get('/_test/errors/fail')->assertServerError();
        SystemErrorModel::query()->update(['status' => SystemErrorStatus::Ignored->value, 'pending_notice' => null]);

        $this->get('/_test/errors/fail')->assertServerError();

        $row = $this->recordedSystemErrors()[0];
        $this->assertSame(SystemErrorStatus::Ignored->value, $row['status']);
        $this->assertNull($row['pending_notice']);
        $this->assertSame(2, (int) $row['occurrences']);
    }

    public function test_an_error_raised_while_recording_is_not_recorded_again(): void
    {
        $recorder = $this->app->make(SystemErrorRecorderInterface::class);
        $listener = static function () use ($recorder): void {
            $recorder->reported(new RuntimeException('raised while recording'));
        };
        DB::listen($listener);

        $recorder->reported(new RuntimeException('the first one'));

        $this->assertCount(1, $this->recordedSystemErrors());
    }
}
