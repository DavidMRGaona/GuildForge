<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Application\Mail\Services\MailStatisticsServiceInterface;
use App\Domain\Mail\Enums\EmailStatus;
use App\Domain\Mail\Repositories\EmailLogRepositoryInterface;
use App\Infrastructure\Mail\Failures\FailedMails;
use App\Infrastructure\Persistence\Eloquent\Models\EmailLogModel;
use Closure;
use Exception;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Message;
use Illuminate\Queue\Worker;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Tests\Support\SystemErrors\InteractsWithSystemErrors;
use Tests\TestCase;
use Throwable;

/**
 * A mail that cannot be sent is written down as failed (core#1130): nothing did, so the panel said
 * that mail worked while none was leaving.
 */
final class FailedMailsAreLoggedTest extends TestCase
{
    use InteractsWithSystemErrors;
    use RefreshDatabase;

    private ?Throwable $failure = null;

    private bool $hangs = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearSystemErrors();

        config(['mail.default' => 'flaky', 'mail.mailers.flaky' => ['transport' => 'flaky']]);
        Mail::extend('flaky', fn (): AbstractTransport => new class(function (): ?Throwable {
            if ($this->hangs) {
                sleep(5);
            }

            return $this->failure;
        }) extends AbstractTransport
        {

            /**
             * @param  Closure(): ?Throwable  $failure
             */
            public function __construct(private readonly Closure $failure)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                $failure = ($this->failure)();

                if ($failure instanceof Throwable) {
                    throw $failure;
                }
            }

            public function __toString(): string
            {
                return 'flaky';
            }
        });
    }

    public function test_a_mail_that_fails_is_written_down_and_still_fails(): void
    {
        $this->failure = new TransportException('Connection refused by mail.example.com');

        $this->assertTrue($this->sendFails('ana@example.com', 'berta@example.com'));

        $logs = EmailLogModel::query()->orderBy('recipient')->get();
        $this->assertSame(['ana@example.com', 'berta@example.com'], $logs->pluck('recipient')->all());
        $this->assertSame([EmailStatus::Failed, EmailStatus::Failed], $logs->pluck('status')->all());
        $log = $logs->firstOrFail();
        $this->assertSame('Connection refused by mail.example.com', $log->error_message);
        $this->assertSame('flaky', $log->mailer);
        $this->assertSame('Subject', $log->subject);
        $this->assertNull($log->sent_at);

        $stats = $this->app->make(MailStatisticsServiceInterface::class)->getStats();
        $this->assertSame(2, $stats->failedToday);
        $this->assertSame(0.0, $stats->deliveryRate);
    }

    public function test_the_reason_keeps_no_address_user_name_or_key(): void
    {
        $this->failure = new TransportException("Failed to authenticate on SMTP server with username \"club\" for ana@example.com using re_AbCdEf123456_ghijklmnop.\nTrace of the server");

        $this->sendFails('ana@example.com');

        $this->assertSame('Failed to authenticate on SMTP server with username "…" for … using ….', EmailLogModel::query()->sole()->error_message);
    }

    public function test_the_message_of_an_unexpected_error_is_not_kept(): void
    {
        $this->failure = new RuntimeException('Something private');

        $this->assertTrue($this->sendFails('ana@example.com'));

        $this->assertSame('RuntimeException', EmailLogModel::query()->sole()->error_message);
    }

    public function test_a_mail_that_leaves_when_tried_again_is_no_failure(): void
    {
        $this->queueMail();
        $this->failure = new TransportException('Busy');
        $this->work();
        $this->assertSame(0, EmailLogModel::query()->count());

        $this->failure = null;
        $this->work();

        $this->assertSame(EmailStatus::Sent, EmailLogModel::query()->sole()->status);
    }

    public function test_a_mail_tried_several_times_counts_once(): void
    {
        $this->queueMail();
        $this->failure = new TransportException('Busy');
        $this->work();
        $this->work();
        $this->assertSame(0, EmailLogModel::query()->count());

        $this->work();

        $this->assertSame(EmailStatus::Failed, EmailLogModel::query()->sole()->status);
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    #[RequiresPhpExtension('pcntl')]
    public function test_a_mail_the_service_never_answers_counts_when_its_job_runs_out_of_time(): void
    {
        $this->hangs = true;
        $this->queueMail();

        $this->workUntilOutOfTime();
        $this->assertSame(0, EmailLogModel::query()->count());

        $this->workUntilOutOfTime();

        $log = EmailLogModel::query()->sole();
        $this->assertSame(EmailStatus::Failed, $log->status);
        $this->assertSame(__('mail.failures.timed_out'), $log->error_message);
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    public function test_a_job_whose_end_is_never_told_does_not_silence_the_next_ones(): void
    {
        $this->app->make(FailedMails::class)->jobStarted('database', $this->createStub(Job::class));
        $this->queueMail();
        $this->failure = new TransportException('Busy');

        $this->work();
        $this->work();
        $this->work();

        $this->assertSame(1, EmailLogModel::query()->count());
    }

    public function test_a_job_that_deletes_itself_and_then_fails_counts(): void
    {
        $this->failure = new TransportException('Busy');
        SendsAfterDeletingItself::dispatch()->onConnection('database');

        $this->work();

        $this->assertSame(1, EmailLogModel::query()->count());
    }

    public function test_a_failure_the_job_goes_on_after_counts_when_it_ends(): void
    {
        $this->failure = new TransportException('Busy');
        dispatch(static function (): void {
            rescue(static fn () => Mail::raw('Text', static fn (Message $message): Message => $message->to('ana@example.com')->subject('Subject')), report: false);
        })->onConnection('database');

        $this->work();

        $this->assertSame(EmailStatus::Failed, EmailLogModel::query()->sole()->status);
    }

    public function test_a_job_run_at_once_does_not_wait_for_another_try(): void
    {
        $this->failure = new TransportException('Busy');

        try {
            dispatch(static function (): void {
                Mail::raw('Text', static fn (Message $message): Message => $message->to('ana@example.com')->subject('Subject'));
            })->onConnection('sync');
            $this->fail('The failure was swallowed.');
        } catch (TransportException) {
            // It goes on to whoever dispatched the job
        }

        $this->assertSame(1, EmailLogModel::query()->count());
    }

    public function test_it_is_kept_when_the_transaction_it_failed_in_is_undone(): void
    {
        $this->failure = new TransportException('Busy');

        try {
            DB::transaction(function (): void {
                Mail::raw('Text', static fn (Message $message): Message => $message->to('ana@example.com')->subject('Subject'));
            });
            $this->fail('The failure was swallowed.');
        } catch (TransportException) {
            $this->assertSame(1, EmailLogModel::query()->count());
        }
    }

    public function test_a_failure_that_cannot_be_written_down_does_not_hide_the_first_one(): void
    {
        $this->failure = new TransportException('Busy');
        $this->mock(EmailLogRepositoryInterface::class)
            ->shouldReceive('countTakenByProviderSince')->andReturn(0)->getMock()
            ->shouldReceive('save')->andThrow(new RuntimeException('Unavailable'));

        $this->expectExceptionObject($this->failure);

        Mail::raw('Text', static fn (Message $message): Message => $message->to('ana@example.com')->subject('Subject'));
    }

    /**
     * Neither the log nor `failed_jobs` is reached by the erasure of personal data (core#1291).
     */
    public function test_a_failed_job_keeps_no_address_the_service_answered_with(): void
    {
        $answer = 'Expected response code "250" but got code "550", with message "550 5.1.1 <ana@example.com>: Recipient rejected".';
        $this->failure = new TransportException($answer, 550, new RuntimeException('Unknown ana@example.com'));
        $this->queueMail();

        $this->work();
        $this->work();
        $this->work();

        $kept = DB::table('failed_jobs')->sole()->exception;
        $this->assertIsString($kept);
        $this->assertStringContainsString('550 5.1.1 <…>: Recipient rejected', $kept);
        $this->assertStringContainsString('Unknown …', $kept);
        $this->assertStringNotContainsString('ana@example.com', $kept);
    }

    public function test_an_address_that_is_not_valid_is_not_repeated_in_the_error(): void
    {
        try {
            Mail::raw('Text', static fn (Message $message): Message => $message->to('ana..perez@example.com')->subject('Subject'));
            $this->fail('The address was accepted.');
        } catch (Exception $exception) {
            $this->assertInstanceOf(RfcComplianceException::class, $exception);
            $this->assertStringContainsString('does not comply with addr-spec', $exception->getMessage());
            $this->assertStringNotContainsString('perez', $exception->getMessage());
        }
    }

    private function queueMail(): void
    {
        dispatch(static function (): void {
            Mail::raw('Text', static fn (Message $message): Message => $message->to('ana@example.com')->subject('Subject'));
        })->onConnection('database');
    }

    /**
     * One try, by the worker of a real queue.
     */
    private function work(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 3, '--backoff' => 0, '--sleep' => 0]);
    }

    /**
     * The worker that watches the clock is the one that stays; here it does not end the process.
     */
    private function workUntilOutOfTime(): void
    {
        $signals = [SIGINT, SIGTERM, SIGQUIT, SIGUSR2, SIGCONT, SIGALRM];
        $before = array_map(pcntl_signal_get_handler(...), $signals);
        $async = pcntl_async_signals();
        Worker::$killOnTimeout = false;

        try {
            Artisan::call('queue:work', ['connection' => 'database', '--max-jobs' => 1, '--stop-when-empty' => true, '--timeout' => 1, '--tries' => 2, '--backoff' => 0, '--sleep' => 0]);
        } finally {
            Worker::$killOnTimeout = true;
            array_map(pcntl_signal(...), $signals, $before);
            pcntl_async_signals($async);
        }
    }

    private function sendFails(string ...$addresses): bool
    {
        try {
            Mail::raw('Text', static fn (Message $message): Message => $message->to($addresses)->subject('Subject'));

            return false;
        } catch (Throwable) {
            return true;
        }
    }
}
