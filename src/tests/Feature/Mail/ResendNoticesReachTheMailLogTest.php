<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Application\Services\SettingsServiceInterface;
use App\Domain\Mail\Enums\EmailStatus;
use App\Infrastructure\Persistence\Eloquent\Models\EmailLogModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Resend\Client;
use Resend\Contracts\Client as ClientContract;
use Resend\Contracts\Transporter;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * What Resend tells about a mail reaches the mail log, and only when Resend signed it (core#1127).
 */
final class ResendNoticesReachTheMailLogTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';

    private const string ID = '56761188-7520-42d8-8898-ff6fc54ce618';

    public function test_a_mail_sent_with_resend_is_marked_when_it_bounces(): void
    {
        $this->useSecret(self::SECRET);
        $transporter = Mockery::mock(Transporter::class);
        $transporter->shouldReceive('request')->once()->andReturn(['id' => self::ID]);
        $this->app->instance(ClientContract::class, new Client($transporter));
        config(['mail.default' => 'resend']);
        Mail::purge('resend');
        Mail::raw('Text', static fn (Message $message): Message => $message->to('ana@example.com')->from('site@example.com')->subject('Subject'));

        $this->notify('email.bounced', ['bounce' => ['type' => 'Permanent', 'subType' => 'General', 'message' => 'Unknown']])->assertOk();

        $this->assertSame(EmailStatus::Bounced, EmailLogModel::query()->sole()->status);
    }

    #[DataProvider('notices')]
    public function test_each_notice_marks_its_mail(string $type, EmailStatus $expected): void
    {
        $this->useSecret(self::SECRET);
        $log = $this->sentMail();

        $this->notify($type)->assertOk();

        $this->assertSame($expected, $log->refresh()->status);
    }

    /**
     * @return iterable<string, array{string, EmailStatus}>
     */
    public static function notices(): iterable
    {
        yield 'a bounce' => ['email.bounced', EmailStatus::Bounced];
        // Resend no longer tries an address that bounced before
        yield 'an address it no longer sends to' => ['email.suppressed', EmailStatus::Bounced];
        yield 'a complaint' => ['email.complained', EmailStatus::Complained];
        yield 'a delivery' => ['email.delivered', EmailStatus::Sent];
    }

    public function test_a_mail_resend_took_and_could_not_send_is_a_failure_with_its_reason(): void
    {
        $this->useSecret(self::SECRET);
        $log = $this->sentMail();

        $this->notify('email.failed', ['failed' => ['reason' => 'reached_daily_quota']])->assertOk();

        $this->assertSame(EmailStatus::Failed, $log->refresh()->status);
        $this->assertSame('reached_daily_quota', $log->error_message);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('unusableReasons')]
    public function test_a_failure_without_a_usable_reason_still_counts(array $data, ?string $kept): void
    {
        $this->useSecret(self::SECRET);
        $log = $this->sentMail();

        $this->notify('email.failed', $data)->assertOk();

        $this->assertSame(EmailStatus::Failed, $log->refresh()->status);
        $this->assertSame($kept, $log->error_message);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?string}>
     */
    public static function unusableReasons(): iterable
    {
        yield 'none' => [[], null];
        yield 'text instead of its details' => [['failed' => 'x'], null];
        yield 'a list' => [['failed' => ['reason' => ['x']]], null];
        yield 'with an address' => [['failed' => ['reason' => 'Invalid recipient ana@example.com']], 'Invalid recipient …'];
    }

    public function test_a_failure_told_later_never_undoes_a_bounce_or_a_complaint(): void
    {
        $this->useSecret(self::SECRET);
        $bounced = EmailLogModel::factory()->bounced()->create(['recipient' => 'ana@example.com', 'message_id' => self::ID]);
        $complained = EmailLogModel::factory()->complained()->create(['recipient' => 'berta@example.com', 'message_id' => self::ID]);

        $this->notify('email.failed', to: ['ana@example.com', 'berta@example.com'])->assertOk();

        $this->assertSame(EmailStatus::Bounced, $bounced->refresh()->status);
        $this->assertSame(EmailStatus::Complained, $complained->refresh()->status);
    }

    public function test_only_the_recipients_named_are_marked(): void
    {
        $this->useSecret(self::SECRET);
        $ana = $this->sentMail();
        $berta = $this->sentMail('berta@example.com');

        $this->notify('email.bounced', to: ['Ana <Ana@example.com>'])->assertOk();

        $this->assertSame(EmailStatus::Bounced, $ana->refresh()->status);
        $this->assertSame(EmailStatus::Sent, $berta->refresh()->status);
    }

    public function test_the_notice_of_another_sites_mail_is_taken_and_changes_nothing(): void
    {
        $this->useSecret(self::SECRET);
        $log = EmailLogModel::factory()->create(['message_id' => 'another-id']);

        // One Resend account may serve several sites; an error here would make it stop telling
        $this->notify('email.bounced')->assertOk();

        $this->assertSame(EmailStatus::Sent, $log->refresh()->status);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('brokenData')]
    public function test_a_notice_without_what_it_needs_breaks_nothing(array $data): void
    {
        $this->useSecret(self::SECRET);
        $log = $this->sentMail();
        $this->sentMail('berta@example.com');

        $this->postSigned(['type' => 'email.bounced', ...$data])->assertOk();

        $this->assertSame(EmailStatus::Sent, $log->refresh()->status);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function brokenData(): iterable
    {
        yield 'no data' => [[]];
        yield 'data that is text' => [['data' => 'text']];
        yield 'an identifier that is a list' => [['data' => ['email_id' => ['x'], 'to' => ['ana@example.com']]]];
        yield 'recipients that are no list' => [['data' => ['email_id' => self::ID, 'to' => 'ana@example.com']]];
        yield 'recipients that are lists' => [['data' => ['email_id' => self::ID, 'to' => [['ana@example.com']]]]];
    }

    #[DataProvider('unusableSecrets')]
    public function test_without_a_usable_secret_no_notice_is_taken(string $secret): void
    {
        $this->useSecret($secret);
        $log = $this->sentMail();

        // Signed with what the package would take that secret for
        $this->notify('email.bounced', secret: $secret)->assertNotFound();

        $this->assertSame(EmailStatus::Sent, $log->refresh()->status);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableSecrets(): iterable
    {
        yield 'none' => [''];
        yield 'only its prefix' => ['whsec_'];
        yield 'too short' => ['whsec_YWJj'];
        yield 'not what Resend gives' => ['whsec_¿clave?'];
    }

    public function test_a_notice_signed_with_another_secret_is_refused(): void
    {
        $this->useSecret(self::SECRET);
        $log = $this->sentMail();

        $this->notify('email.bounced', secret: 'whsec_'.base64_encode(str_repeat('x', 24)))->assertForbidden();

        $this->assertSame(EmailStatus::Sent, $log->refresh()->status);
    }

    public function test_an_unsigned_notice_is_refused(): void
    {
        $this->useSecret(self::SECRET);
        $log = $this->sentMail();

        $this->postJson('/resend/webhook', $this->payload('email.bounced', [], ['ana@example.com']))->assertForbidden();

        $this->assertSame(EmailStatus::Sent, $log->refresh()->status);
    }

    private function useSecret(string $secret): void
    {
        $settings = $this->app->make(SettingsServiceInterface::class);
        $secret === '' ? $settings->set('mail_resend_webhook_secret', '') : $settings->setEncrypted('mail_resend_webhook_secret', $secret);
    }

    private function sentMail(string $address = 'ana@example.com'): EmailLogModel
    {
        return EmailLogModel::factory()->create(['recipient' => $address, 'message_id' => self::ID]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $to
     * @return TestResponse<Response>
     */
    private function notify(string $type, array $data = [], array $to = ['ana@example.com'], string $secret = self::SECRET): TestResponse
    {
        return $this->postSigned($this->payload($type, $data, $to), $secret);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $to
     * @return array<string, mixed>
     */
    private function payload(string $type, array $data, array $to): array
    {
        return ['type' => $type, 'created_at' => '2026-12-22T10:00:00.000Z', 'data' => ['email_id' => self::ID, 'to' => $to, ...$data]];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return TestResponse<Response>
     */
    private function postSigned(array $payload, string $secret = self::SECRET): TestResponse
    {
        $time = (string) time();
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $key = base64_decode(str_replace('whsec_', '', $secret));
        $signature = base64_encode(hash_hmac('sha256', "msg_1.{$time}.{$body}", $key, true));

        return $this->postJson('/resend/webhook', $payload, ['svix-id' => 'msg_1', 'svix-timestamp' => $time, 'svix-signature' => "v1,{$signature}"]);
    }
}
