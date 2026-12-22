<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Services;

use App\Application\Mail\DTOs\Response\ConnectionTestResultDTO;
use App\Application\Mail\Services\EmailQuotaServiceInterface;
use App\Application\Mail\Services\MailConfigurationServiceInterface;
use App\Application\Mail\Services\MailTestServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Mail\TestMail;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Mail;

final readonly class MailTestService implements MailTestServiceInterface
{
    public function __construct(private ?TimezoneServiceInterface $timezone = null) {}

    public function testSmtpConnection(): ConnectionTestResultDTO
    {
        $host = Config::get('mail.mailers.smtp.host', '');
        $port = (int) Config::get('mail.mailers.smtp.port', 587);

        if ($host === '' || $host === null) {
            return new ConnectionTestResultDTO(
                success: false,
                errorMessage: 'No SMTP host configured.',
            );
        }

        $startTime = hrtime(true);

        try {
            $socket = @fsockopen($host, $port, $errno, $errstr, 10);

            if ($socket === false) {
                return new ConnectionTestResultDTO(
                    success: false,
                    responseTimeMs: $this->elapsedMs($startTime),
                    errorMessage: "Connection failed: {$errstr} (errno: {$errno})",
                );
            }

            $response = fgets($socket, 512);
            fclose($socket);

            return new ConnectionTestResultDTO(
                success: true,
                responseTimeMs: $this->elapsedMs($startTime),
                serverResponse: $response !== false ? trim($response) : null,
            );
        } catch (\Throwable $e) {
            return new ConnectionTestResultDTO(
                success: false,
                responseTimeMs: $this->elapsedMs($startTime),
                errorMessage: $e->getMessage(),
            );
        }
    }

    public function sendTestEmail(string $to): ConnectionTestResultDTO
    {
        $startTime = hrtime(true);

        try {
            $stopped = $this->whyItWouldNotLeave();

            if ($stopped !== null) {
                return new ConnectionTestResultDTO(success: false, errorMessage: $stopped);
            }

            $driver = (string) Config::get('mail.default', 'smtp');
            $timestamp = ($this->timezone ?? app(TimezoneServiceInterface::class))->format(now(), 'd/m/Y H:i:s');

            Mail::to($to)->send(new TestMail($driver, $timestamp));

            return new ConnectionTestResultDTO(
                success: true,
                responseTimeMs: $this->elapsedMs($startTime),
            );
        } catch (\Throwable $e) {
            return new ConnectionTestResultDTO(
                success: false,
                responseTimeMs: $this->elapsedMs($startTime),
                errorMessage: $e->getMessage(),
            );
        }
    }

    /**
     * A mail the settings stop is dropped without an error, and the test would say it was sent.
     */
    private function whyItWouldNotLeave(): ?string
    {
        if (! app(MailConfigurationServiceInterface::class)->isMailEnabled()) {
            return (string) __('filament.mail.notifications.sending_disabled');
        }

        if (! app(EmailQuotaServiceInterface::class)->canSendEmail()) {
            return (string) __('filament.mail.notifications.limit_reached');
        }

        return null;
    }

    private function elapsedMs(int $startNs): int
    {
        return (int) ((hrtime(true) - $startNs) / 1_000_000);
    }
}
