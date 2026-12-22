<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Domain\Mail\Enums\EmailStatus;
use App\Infrastructure\Persistence\Eloquent\Models\EmailLogModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/**
 * A Resend that takes the connection and never answers must not keep the queue waiting (core#1130): a
 * worker cannot stop a request under way, so the request has to give up by itself.
 */
final class SilentResendTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const int WORKER_TIMEOUT = 60;

    protected function tearDown(): void
    {
        putenv('RESEND_BASE_URL');

        parent::tearDown();
    }

    public function test_the_request_gives_up_and_the_mail_counts_as_failed(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($server);
        putenv('RESEND_BASE_URL=http://'.stream_socket_get_name($server, false));
        config(['mail.default' => 'resend', 'resend.api_key' => 're_test', 'resend.timeout' => 1]);

        try {
            Mail::raw('Text', static fn (Message $message): Message => $message->to('ana@example.com')->subject('Subject'));
            $this->fail('The mail left.');
        } catch (TransportException) {
            $this->assertSame(EmailStatus::Failed, EmailLogModel::query()->sole()->status);
        } finally {
            fclose($server);
        }
    }

    public function test_it_gives_up_before_the_worker_ends_the_job(): void
    {
        $limit = config('resend.timeout');

        $this->assertIsInt($limit);
        $this->assertGreaterThan(0, $limit);
        $this->assertLessThan(self::WORKER_TIMEOUT, $limit);
    }
}
