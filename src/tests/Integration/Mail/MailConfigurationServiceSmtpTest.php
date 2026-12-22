<?php

declare(strict_types=1);

namespace Tests\Integration\Mail;

use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\SiteBrandingServiceInterface;
use App\Infrastructure\Mail\Services\MailConfigurationService;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Mail;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Tests\TestCase;

/**
 * The «Cifrado» setting of the panel decides how the SMTP transport connects.
 * Laravel 13 reads `scheme` (or falls back to the port) and hands every other
 * key of the mailer to Symfony as a DSN option, `require_tls` included.
 */
final class MailConfigurationServiceSmtpTest extends TestCase
{
    /**
     * @return array<string, array{string, int, string, bool}>
     */
    public static function encryptionChoices(): array
    {
        return [
            'SSL on 465' => ['ssl', 465, 'smtps', false],
            'SSL on 587' => ['ssl', 587, 'smtps', false],
            'TLS on 587' => ['tls', 587, 'smtp', true],
            'TLS on 25' => ['tls', 25, 'smtp', true],
            'TLS on 465 is implicit TLS' => ['tls', 465, 'smtps', false],
            'none on 587' => ['', 587, 'smtp', false],
            'none on 465 still talks TLS' => ['', 465, 'smtps', false],
        ];
    }

    #[DataProvider('encryptionChoices')]
    public function test_the_encryption_choice_decides_the_scheme(
        string $encryption,
        int $port,
        string $scheme,
        bool $requiresTls,
    ): void {
        $this->applySmtp(['mail_smtp_encryption' => $encryption, 'mail_smtp_port' => (string) $port]);

        $this->assertSame($scheme, Config::get('mail.mailers.smtp.scheme'));
        $this->assertSame($requiresTls, Config::get('mail.mailers.smtp.require_tls'));
        $this->assertNull(Config::get('mail.mailers.smtp.encryption'));
    }

    #[DataProvider('encryptionChoices')]
    public function test_the_built_transport_follows_the_choice(
        string $encryption,
        int $port,
        string $scheme,
        bool $requiresTls,
    ): void {
        $this->applySmtp(['mail_smtp_encryption' => $encryption, 'mail_smtp_port' => (string) $port]);

        $transport = $this->smtpTransport();
        $stream = $transport->getStream();

        $this->assertInstanceOf(SocketStream::class, $stream);
        $this->assertSame($scheme === 'smtps', $stream->isTLS());
        $this->assertSame($requiresTls, $this->flag($transport, 'requireTls'));
        // «Ninguno» never forbids encryption: STARTTLS is still used when the server offers it
        $this->assertTrue($this->flag($transport, 'autoTls'));
    }

    public function test_an_unknown_value_requires_starttls(): void
    {
        $this->applySmtp(['mail_smtp_encryption' => 'starttls', 'mail_smtp_port' => '587']);

        $this->assertSame('smtp', Config::get('mail.mailers.smtp.scheme'));
        $this->assertTrue(Config::get('mail.mailers.smtp.require_tls'));
    }

    public function test_the_choice_is_read_without_case_or_spaces(): void
    {
        $this->applySmtp(['mail_smtp_encryption' => ' SSL ', 'mail_smtp_port' => '587']);

        $this->assertSame('smtps', Config::get('mail.mailers.smtp.scheme'));
    }

    public function test_without_a_port_of_its_own_the_configured_port_decides(): void
    {
        Config::set('mail.mailers.smtp.port', 465);
        Config::set('mail.server');

        $this->applySmtp(['mail_smtp_encryption' => '']);

        $this->assertSame('smtps', Config::get('mail.mailers.smtp.scheme'));
    }

    public function test_a_choice_never_saved_leaves_the_environment_alone(): void
    {
        Config::set('mail.mailers.smtp.scheme', 'smtps');
        Config::set('mail.server');

        $this->applySmtp(['mail_smtp_port' => '587']);

        $this->assertSame('smtps', Config::get('mail.mailers.smtp.scheme'));
        $this->assertNull(Config::get('mail.mailers.smtp.require_tls'));
    }

    public function test_a_later_choice_replaces_an_earlier_one(): void
    {
        $this->applySmtp(['mail_smtp_encryption' => 'tls', 'mail_smtp_port' => '587']);
        $this->applySmtp(['mail_smtp_encryption' => '', 'mail_smtp_port' => '587']);

        $this->assertSame('smtp', Config::get('mail.mailers.smtp.scheme'));
        $this->assertFalse(Config::get('mail.mailers.smtp.require_tls'));
    }

    /**
     * @param  array<string, string>  $stored
     */
    private function applySmtp(array $stored): void
    {
        $values = ['mail_driver' => 'smtp', 'mail_smtp_host' => 'smtp.example.com'] + $stored;

        $settings = Mockery::mock(SettingsServiceInterface::class);
        $settings->shouldReceive('get')->andReturnUsing(
            fn (string $key, mixed $default = null): mixed => $values[$key] ?? $default,
        );
        $settings->shouldReceive('getEncrypted')->andReturnNull();

        $service = new MailConfigurationService($settings, Mockery::mock(SiteBrandingServiceInterface::class));
        $service->applyToRuntime();
    }

    private function smtpTransport(): EsmtpTransport
    {
        Mail::purge('smtp');
        $transport = Mail::mailer('smtp')->getSymfonyTransport();

        $this->assertInstanceOf(EsmtpTransport::class, $transport);

        return $transport;
    }

    private function flag(EsmtpTransport $transport, string $property): bool
    {
        $value = (new ReflectionProperty(EsmtpTransport::class, $property))->getValue($transport);

        $this->assertIsBool($value);

        return $value;
    }
}
