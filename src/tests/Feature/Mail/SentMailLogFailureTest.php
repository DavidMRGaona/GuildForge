<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Domain\Mail\Entities\EmailLog;
use App\Domain\Mail\Repositories\EmailLogRepositoryInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Mail\Message;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * A mail is written down once it has already gone out (core#1107): a failure there must not reach
 * whoever sent it, or a queued mail would be tried again and arrive twice.
 */
final class SentMailLogFailureTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_a_mail_that_cannot_be_written_down_counts_as_sent(): void
    {
        $this->failWith(static fn (): never => throw new RuntimeException('Unavailable'));
        $log = Log::spy();

        $this->send('person@example.com');

        $this->assertSame(1, $this->deliveries());
        // The address is personal data: it stays out of the log
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context === ['exception' => RuntimeException::class, 'code' => 0] && ! str_contains($message, '@'),
        );
    }

    public function test_a_subject_longer_than_its_column_is_logged_cut(): void
    {
        $this->send('person@example.com', str_repeat('ñ', 300));

        $this->assertSame(str_repeat('ñ', 255), DB::table('email_logs')->where('recipient', 'person@example.com')->sole()->subject);
    }

    public function test_the_transaction_it_was_sent_in_can_go_on(): void
    {
        $user = UserModel::factory()->create(['display_name' => 'Before']);
        $this->failWith(static fn (): mixed => DB::select('select missing_column from users'));

        DB::transaction(function () use ($user): void {
            $this->send('person@example.com');
            $user->update(['display_name' => 'After']);
        });

        $this->assertSame('After', $user->fresh()?->display_name);
    }

    public function test_a_failure_that_loses_the_transaction_stops_whoever_opened_it(): void
    {
        $this->failWith(static function (): never {
            DB::rollBack(0);

            throw new RuntimeException('server closed the connection unexpectedly');
        });

        $this->expectExceptionMessage('server closed the connection unexpectedly');

        DB::transaction(fn () => $this->send('person@example.com'));
    }

    /**
     * @param  Closure(EmailLog): mixed  $failure
     */
    private function failWith(Closure $failure): void
    {
        $repository = Mockery::mock(EmailLogRepositoryInterface::class);
        $repository->shouldReceive('save')->andReturnUsing(static function (EmailLog $log) use ($failure): void {
            $failure($log);
        });
        $this->app->instance(EmailLogRepositoryInterface::class, $repository);
    }

    private function send(string $address, string $subject = 'Test'): void
    {
        Mail::raw('Test', static function (Message $message) use ($address, $subject): void {
            $message->to($address)->subject($subject);
        });
    }

    private function deliveries(): int
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);

        return $transport->messages()->count();
    }
}
