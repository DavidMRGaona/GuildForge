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
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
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

    public function test_validation_and_missing_pages_are_not_errors(): void
    {
        $this->get('/_test/errors/validation')->assertRedirect();
        $this->get('/_test/errors/missing')->assertNotFound();

        $this->assertSame([], $this->recordedSystemErrors());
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

    public function test_an_error_while_impersonating_is_kept_without_the_account(): void
    {
        $this->useOwnSystemErrorsDatabase();
        $admin = UserModel::factory()->admin()->create();
        $member = UserModel::factory()->create();
        $this->actingAs($admin);
        $this->app->make(ImpersonationServiceInterface::class)->start($admin, $member, ImpersonationMode::Simulate);

        $this->get('/_test/errors/fail')->assertServerError();

        $rows = $this->recordedSystemErrors();
        $this->assertCount(1, $rows);
        $encoded = (string) json_encode($rows);
        $this->assertStringNotContainsString((string) $admin->id, $encoded);
        $this->assertStringNotContainsString((string) $member->id, $encoded);
    }

    public function test_a_database_that_cannot_be_written_throws_nothing_and_logs_no_message(): void
    {
        config(['database.connections.'.SystemErrorDatabase::CONNECTION => [
            'driver' => 'sqlite',
            'database' => '/nonexistent/dir/system-errors.sqlite',
        ]]);
        $warnings = [];
        Log::listen(static function ($message) use (&$warnings): void {
            $warnings[] = $message;
        });

        $this->app->make(SystemErrorRecorderInterface::class)->reported(new RuntimeException('failed for '.self::SECRET));

        $this->assertCount(1, $warnings);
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
