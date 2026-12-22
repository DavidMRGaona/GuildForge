<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Application\Mail\Services\MailStatisticsServiceInterface;
use App\Domain\Mail\Enums\EmailStatus;
use App\Domain\Mail\Repositories\EmailLogRepositoryInterface;
use App\Infrastructure\Persistence\Eloquent\Models\EmailLogModel;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;
use Throwable;

/**
 * A mail that cannot be sent is written down as failed (core#1130): nothing did, so the panel said
 * that mail worked while none was leaving.
 */
final class FailedMailsAreLoggedTest extends TestCase
{
    use LazilyRefreshDatabase;

    private ?Throwable $failure = null;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mail.default' => 'flaky', 'mail.mailers.flaky' => ['transport' => 'flaky']]);
        Mail::extend('flaky', fn (): AbstractTransport => new class(fn (): ?Throwable => $this->failure) extends AbstractTransport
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
