<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Application\Mail\Services\MailTestServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Mail\Message;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The switch of the mail settings (core#1131): the panel and its guide say that turned off no mail leaves,
 * and nothing read it.
 */
final class MailSwitchTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[DataProvider('offValues')]
    public function test_turned_off_no_mail_leaves(string $off): void
    {
        $this->settings()->set('mail_enabled', $off);

        $this->send();
        UserModel::factory()->unverified()->create()->sendEmailVerificationNotification();

        $this->assertSame(0, $this->deliveries());
        $this->assertSame(0, DB::table('email_logs')->count());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function offValues(): iterable
    {
        // What the switch of the panel stores when it is off
        yield 'as the panel stores it' => [''];
        yield 'zero' => ['0'];
    }

    public function test_turned_on_or_never_touched_mail_leaves(): void
    {
        $this->send();
        $this->settings()->set('mail_enabled', '0');
        $this->send();
        $this->settings()->set('mail_enabled', '1');
        $this->send();

        $this->assertSame(2, $this->deliveries());
    }

    public function test_turned_on_the_sending_limit_still_stops_mail(): void
    {
        $this->settings()->set('mail_enabled', '1');
        $this->settings()->set('mail_quota_daily_limit', '1');

        $this->send();
        $this->send();

        $this->assertSame(1, $this->deliveries());
    }

    public function test_the_test_mail_says_why_it_does_not_leave(): void
    {
        $this->settings()->set('mail_enabled', '0');
        $off = $this->app->make(MailTestServiceInterface::class)->sendTestEmail('person@example.com');

        $this->assertFalse($off->success);
        $this->assertSame(__('filament.mail.notifications.sending_disabled'), $off->errorMessage);

        $this->settings()->set('mail_enabled', '1');
        $this->settings()->set('mail_quota_daily_limit', '1');
        $this->send();
        $limit = $this->app->make(MailTestServiceInterface::class)->sendTestEmail('person@example.com');

        $this->assertFalse($limit->success);
        $this->assertSame(__('filament.mail.notifications.limit_reached'), $limit->errorMessage);
    }

    private function send(): void
    {
        Mail::raw('Text', static fn (Message $message): Message => $message->to('person@example.com')->subject('Subject'));
    }

    private function deliveries(): int
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);

        return $transport->messages()->count();
    }

    private function settings(): SettingsServiceInterface
    {
        return $this->app->make(SettingsServiceInterface::class);
    }
}
