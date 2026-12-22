<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Application\Mail\Services\EmailQuotaServiceInterface;
use App\Application\Mail\Services\MailStatisticsServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Mail\Enums\EmailStatus;
use App\Infrastructure\Mail\Ses\SnsMessageValidatorInterface;
use App\Infrastructure\Persistence\Eloquent\Models\EmailLogModel;
use Aws\MockHandler;
use Aws\Result;
use Aws\Ses\SesClient;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Mail\Message;
use Illuminate\Mail\Transport\SesTransport;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

/**
 * What the provider tells about a mail finds it in the log by the identifier the provider gave when
 * taking it (core#1120): it was never kept, so every mail stayed as sent.
 */
final class ProviderNoticesReachTheMailLogTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_a_bounce_marks_only_whoever_it_bounced_for(): void
    {
        $this->useSesApi('ses-id-1');
        $this->send('Ana@example.com', 'berta@example.com');

        $this->notify('Bounce', 'ses-id-1', ['ana@example.com']);

        $this->assertSame(EmailStatus::Bounced, $this->statusOf('Ana@example.com'));
        $this->assertSame(EmailStatus::Sent, $this->statusOf('berta@example.com'));
    }

    public function test_a_complaint_marks_its_mail(): void
    {
        $this->useSesApi('ses-id-2');
        $this->send('ana@example.com');

        $this->notify('Complaint', 'ses-id-2', ['ana@example.com']);

        $this->assertSame(EmailStatus::Complained, $this->statusOf('ana@example.com'));
    }

    public function test_an_automatic_reply_is_no_bounce(): void
    {
        EmailLogModel::factory()->create(['recipient' => 'ana@example.com', 'message_id' => 'ses-id-5']);

        $this->notify('Bounce', 'ses-id-5', ['ana@example.com'], ['bounceType' => 'Transient', 'bounceSubType' => 'AutoReply']);

        $this->assertSame(EmailStatus::Sent, $this->statusOf('ana@example.com'));
    }

    public function test_a_bounce_told_later_never_undoes_a_complaint(): void
    {
        EmailLogModel::factory()->complained()->create(['recipient' => 'ana@example.com', 'message_id' => 'ses-id-6']);

        $this->notify('Bounce', 'ses-id-6', ['ana@example.com']);

        $this->assertSame(EmailStatus::Complained, $this->statusOf('ana@example.com'));
    }

    public function test_a_notice_whose_recipients_are_no_list_breaks_nothing(): void
    {
        EmailLogModel::factory()->count(2)->create(['message_id' => 'ses-id-7']);

        $this->notify('Bounce', 'ses-id-7', [], ['bouncedRecipients' => 'ana@example.com']);

        $this->assertSame(0, EmailLogModel::query()->where('status', EmailStatus::Bounced)->count());
    }

    public function test_the_identifier_an_smtp_server_gives_is_kept_too(): void
    {
        // Symfony's SMTP transport reads it from the server's answer and leaves it in the sent message
        $this->useTransport(new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                $message->setMessageId('smtp-id-1');
            }

            public function __toString(): string
            {
                return 'fake';
            }
        });
        $this->send('ana@example.com');

        $this->notify('Bounce', 'smtp-id-1', ['ana@example.com']);

        $this->assertSame(EmailStatus::Bounced, $this->statusOf('ana@example.com'));
    }

    public function test_the_only_mail_of_an_identifier_is_marked_even_if_the_provider_writes_the_address_otherwise(): void
    {
        EmailLogModel::factory()->create(['recipient' => 'ana@example.com', 'message_id' => 'ses-id-3']);

        $this->notify('Bounce', 'ses-id-3', ['ana+forwarded@example.org']);

        $this->assertSame(EmailStatus::Bounced, $this->statusOf('ana@example.com'));
    }

    public function test_with_several_recipients_and_none_of_them_named_nothing_is_marked(): void
    {
        EmailLogModel::factory()->create(['recipient' => 'ana@example.com', 'message_id' => 'ses-id-4']);
        EmailLogModel::factory()->create(['recipient' => 'berta@example.com', 'message_id' => 'ses-id-4']);

        $this->notify('Bounce', 'ses-id-4', ['somebody@example.org']);

        $this->assertSame(EmailStatus::Sent, $this->statusOf('ana@example.com'));
        $this->assertSame(EmailStatus::Sent, $this->statusOf('berta@example.com'));
    }

    public function test_a_mail_that_bounced_still_counts_towards_the_sending_limit(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set('mail_quota_daily_limit', '2');
        EmailLogModel::factory()->bounced()->create();
        EmailLogModel::factory()->complained()->create();

        $quota = $this->app->make(EmailQuotaServiceInterface::class);

        $this->assertFalse($quota->canSendEmail());
        $this->assertSame(2, $quota->getQuotaStatus()->dailyUsed);
    }

    public function test_the_statistics_count_a_bounce_as_sent_but_not_as_delivered(): void
    {
        EmailLogModel::factory()->count(6)->create();
        EmailLogModel::factory()->complained()->create();
        EmailLogModel::factory()->bounced()->count(2)->create();
        EmailLogModel::factory()->failed()->create();

        $stats = $this->app->make(MailStatisticsServiceInterface::class)->getStats();

        $this->assertSame(9, $stats->sentToday);
        $this->assertSame(9, $stats->sentThisMonth);
        $this->assertSame(1, $stats->failedToday);
        // A complaint did arrive
        $this->assertSame(70.0, $stats->deliveryRate);
    }

    private function useSesApi(string $messageId): void
    {
        $handler = new MockHandler;
        $handler->append(new Result(['MessageId' => $messageId]));

        $this->useTransport(new SesTransport(new SesClient([
            'version' => 'latest',
            'region' => 'eu-west-1',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'handler' => $handler,
        ])));
    }

    private function useTransport(AbstractTransport $transport): void
    {
        config(['mail.default' => 'fake', 'mail.mailers.fake' => ['transport' => 'fake']]);
        Mail::extend('fake', static fn (): AbstractTransport => $transport);
    }

    private function send(string ...$addresses): void
    {
        Mail::raw('Text', static fn (Message $message): Message => $message->to($addresses)->subject('Subject'));
    }

    /**
     * @param  list<string>  $addresses
     * @param  array<string, string>  $details
     */
    private function notify(string $type, string $messageId, array $addresses, array $details = []): void
    {
        $this->mock(SnsMessageValidatorInterface::class)->shouldReceive('isValid')->andReturnTrue();
        $recipients = array_map(static fn (string $address): array => ['emailAddress' => $address], $addresses);

        $this->postJson('/api/webhooks/ses', [
            'Type' => 'Notification',
            'Message' => json_encode([
                'notificationType' => $type,
                ...($type === 'Bounce'
                    ? ['bounce' => ['bounceType' => 'Permanent', 'bouncedRecipients' => $recipients, ...$details]]
                    : ['complaint' => ['complainedRecipients' => $recipients]]),
                'mail' => ['messageId' => $messageId],
            ], JSON_THROW_ON_ERROR),
        ])->assertOk();
    }

    private function statusOf(string $address): EmailStatus
    {
        return EmailLogModel::query()->where('recipient', $address)->sole()->status;
    }
}
