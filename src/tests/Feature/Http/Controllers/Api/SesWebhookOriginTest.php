<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Controllers\Api;

use App\Domain\Mail\Enums\EmailStatus;
use App\Infrastructure\Persistence\Eloquent\Models\EmailLogModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Notices count only when the notification service of Amazon itself signs them, and the site visits only
 * that service. Signed here with a key of the test, whose public half stands for the certificate.
 */
final class SesWebhookOriginTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string CERTIFICATE = 'https://sns.eu-west-1.amazonaws.com/SimpleNotificationService-0123abc.pem';

    private const string CONFIRMATION = 'https://sns.eu-west-1.amazonaws.com/?Action=ConfirmSubscription&TopicArn=arn:aws:sns:eu-west-1:123456789012:mail&Token=abc';

    private OpenSSLAsymmetricKey $key;

    private string $publicKey;

    protected function setUp(): void
    {
        parent::setUp();

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertInstanceOf(OpenSSLAsymmetricKey::class, $key);
        $details = openssl_pkey_get_details($key);
        $this->assertIsArray($details);
        $this->key = $key;
        $this->publicKey = $details['key'];
    }

    public function test_a_notice_signed_by_the_service_counts(): void
    {
        Http::fake(['*' => Http::response($this->publicKey)]);
        $log = EmailLogModel::factory()->create(['message_id' => 'ses-id']);

        $this->bounce(self::CERTIFICATE)->assertOk();

        $this->assertSame(EmailStatus::Bounced, $log->refresh()->status);
    }

    #[DataProvider('otherCertificates')]
    public function test_a_certificate_from_anywhere_else_is_refused_without_asking_for_it(string $url): void
    {
        Http::fake(['*' => Http::response($this->publicKey)]);
        $log = EmailLogModel::factory()->create(['message_id' => 'ses-id']);

        $this->bounce($url)->assertForbidden();

        $this->assertSame(EmailStatus::Sent, $log->refresh()->status);
        Http::assertNothingSent();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherCertificates(): iterable
    {
        yield 'another service of the same provider' => ['https://files.s3.amazonaws.com/cert.pem'];
        yield 'a name that only starts alike' => ['https://sns.files.s3.amazonaws.com/cert.pem'];
        yield 'a name that only ends alike' => ['https://my-sns.eu-west-1.amazonaws.com/cert.pem'];
        yield 'another domain after it' => ['https://sns.eu-west-1.amazonaws.com.example.org/cert.pem'];
        yield 'a user name that looks like it' => ['https://sns.eu-west-1.amazonaws.com@example.org/cert.pem'];
        yield 'a backslash' => ['https://example.org\\@sns.eu-west-1.amazonaws.com/cert.pem'];
        yield 'another port' => ['https://sns.eu-west-1.amazonaws.com:8443/cert.pem'];
        yield 'without encryption' => ['http://sns.eu-west-1.amazonaws.com/cert.pem'];
        yield 'an answer of the service that is no certificate' => ['https://sns.eu-west-1.amazonaws.com/?Action=ListTopics&x=.pem'];
        yield 'a storage region that looks like one of the service' => ['https://sns.s3-eu-west-1.amazonaws.com/cert.pem'];
        yield 'the storage service itself' => ['https://sns.s3.amazonaws.com/cert.pem'];
    }

    public function test_a_certificate_that_sends_elsewhere_is_not_followed(): void
    {
        Http::fake([
            'sns.eu-west-1.amazonaws.com/*' => Http::response('', 302, ['Location' => 'https://example.org/cert.pem']),
            '*' => Http::response($this->publicKey),
        ]);

        $this->bounce(self::CERTIFICATE)->assertForbidden();

        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), 'example.org'));
    }

    public function test_a_site_that_names_its_topic_takes_no_other(): void
    {
        Http::fake(['*' => Http::response($this->publicKey)]);
        $log = EmailLogModel::factory()->create(['message_id' => 'ses-id']);
        config(['services.ses.sns_topic_arn' => 'arn:aws:sns:eu-west-1:999999999999:ours']);

        $this->bounce(self::CERTIFICATE)->assertForbidden();
        $this->confirm(self::CONFIRMATION)->assertForbidden();

        $this->assertSame(EmailStatus::Sent, $log->refresh()->status);
        Http::assertNothingSent();

        config(['services.ses.sns_topic_arn' => 'arn:aws:sns:eu-west-1:123456789012:mail']);
        $this->bounce(self::CERTIFICATE)->assertOk();

        $this->assertSame(EmailStatus::Bounced, $log->refresh()->status);
    }

    #[DataProvider('signedFields')]
    public function test_a_signed_field_that_is_no_text_is_refused(string $field): void
    {
        Http::fake(['*' => Http::response($this->publicKey)]);

        $this->postJson('/api/webhooks/ses', [
            'Type' => 'Notification',
            'SignatureVersion' => '1',
            'Signature' => base64_encode('signature'),
            'SigningCertURL' => self::CERTIFICATE,
            $field => ['a list'],
        ])->assertForbidden();

        Http::assertNothingSent();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function signedFields(): iterable
    {
        foreach (['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn'] as $field) {
            yield $field => [$field];
        }
    }

    public function test_a_certificate_the_service_cannot_give_now_is_asked_for_again_later(): void
    {
        Http::fake(['*' => Http::response('', 503)]);

        $this->bounce(self::CERTIFICATE)->assertServerError();
    }

    public function test_a_subscription_is_confirmed_at_the_service(): void
    {
        Http::fake(['*' => Http::response($this->publicKey)]);

        $this->confirm(self::CONFIRMATION)->assertOk();

        Http::assertSent(static fn (Request $request): bool => $request->url() === self::CONFIRMATION);
    }

    #[DataProvider('otherConfirmations')]
    public function test_a_subscription_never_makes_the_site_visit_another_address(string $url): void
    {
        Http::fake(['*' => Http::response($this->publicKey)]);

        $this->confirm($url)->assertBadRequest();

        // Only the certificate
        Http::assertSentCount(1);
        Http::assertSent(static fn (Request $request): bool => $request->url() === self::CERTIFICATE);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherConfirmations(): iterable
    {
        yield 'an internal address' => ['http://127.0.0.1/admin'];
        yield 'another site' => ['https://example.org/?Action=ConfirmSubscription'];
        yield 'another service of the same provider' => ['https://files.s3.amazonaws.com/?Action=ConfirmSubscription'];
        yield 'another request to the service' => ['https://sns.eu-west-1.amazonaws.com/?Action=Publish&Message=x'];
    }

    public function test_a_confirmation_that_sends_elsewhere_is_not_followed(): void
    {
        Http::fake([
            'sns.eu-west-1.amazonaws.com/SimpleNotificationService*' => Http::response($this->publicKey),
            'sns.eu-west-1.amazonaws.com/*' => Http::response('', 302, ['Location' => 'http://127.0.0.1/admin']),
            '*' => Http::response(''),
        ]);

        $this->confirm(self::CONFIRMATION)->assertStatus(502);

        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '127.0.0.1'));
    }

    /**
     * @return TestResponse<Response>
     */
    private function bounce(string $certificate): TestResponse
    {
        return $this->notify([
            'Type' => 'Notification',
            'Message' => json_encode([
                'notificationType' => 'Bounce',
                'bounce' => ['bounceType' => 'Permanent', 'bouncedRecipients' => [['emailAddress' => 'ana@example.com']]],
                'mail' => ['messageId' => 'ses-id'],
            ], JSON_THROW_ON_ERROR),
        ], ['Message', 'MessageId', 'Timestamp', 'TopicArn', 'Type'], $certificate);
    }

    /**
     * @return TestResponse<Response>
     */
    private function confirm(string $url): TestResponse
    {
        return $this->notify([
            'Type' => 'SubscriptionConfirmation',
            'Message' => 'Confirm it.',
            'SubscribeURL' => $url,
            'Token' => 'abc',
        ], ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'], self::CERTIFICATE);
    }

    /**
     * @param  array<string, string>  $notice
     * @param  list<string>  $signed
     * @return TestResponse<Response>
     */
    private function notify(array $notice, array $signed, string $certificate): TestResponse
    {
        $notice += [
            'MessageId' => 'notice-id',
            'TopicArn' => 'arn:aws:sns:eu-west-1:123456789012:mail',
            'Timestamp' => '2026-12-22T10:00:00.000Z',
        ];
        $text = implode('', array_map(static fn (string $field): string => "{$field}\n{$notice[$field]}\n", $signed));
        openssl_sign($text, $signature, $this->key, OPENSSL_ALGO_SHA1);

        return $this->postJson('/api/webhooks/ses', [
            ...$notice,
            'SignatureVersion' => '1',
            'Signature' => base64_encode($signature),
            'SigningCertURL' => $certificate,
        ]);
    }
}
