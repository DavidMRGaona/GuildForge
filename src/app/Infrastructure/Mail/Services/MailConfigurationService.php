<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Services;

use App\Application\Mail\DTOs\Response\MailConfigurationResponseDTO;
use App\Application\Mail\DTOs\UpdateMailConfigurationDTO;
use App\Application\Mail\Services\MailConfigurationServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\SiteBrandingServiceInterface;
use App\Domain\Mail\Enums\MailDriver;
use App\Domain\Mail\Enums\SmtpEncryption;
use App\Domain\Mail\Events\MailConfigurationUpdated;
use Illuminate\Support\Facades\Config;

final readonly class MailConfigurationService implements MailConfigurationServiceInterface
{
    /** Everything the panel's choices are written over. */
    private const array SERVER_KEYS = ['mail.default', 'mail.from', 'mail.mailers.smtp', 'services.ses', 'services.resend', 'resend.api_key'];

    /** Where the server's own values are kept, cached with the rest of the configuration. */
    private const string SERVER_CONFIGURATION = 'mail.server';

    public function __construct(
        private SettingsServiceInterface $settingsService,
        private SiteBrandingServiceInterface $siteBranding,
    ) {}

    public function getConfiguration(): MailConfigurationResponseDTO
    {
        return new MailConfigurationResponseDTO(
            enabled: $this->isMailEnabled(),
            driver: (string) $this->settingsService->get('mail_driver', '') ?: $this->serverDriver(),
            fromAddress: (string) $this->settingsService->get('mail_from_address', ''),
            fromName: (string) $this->settingsService->get('mail_from_name', ''),
            smtpHost: $this->getStringOrNull('mail_smtp_host'),
            smtpPort: $this->getIntOrNull('mail_smtp_port'),
            smtpUsername: $this->getStringOrNull('mail_smtp_username'),
            hasSmtpPassword: $this->settingsService->get('mail_smtp_password', '') !== '',
            smtpEncryption: $this->getStringOrNull('mail_smtp_encryption'),
            smtpTimeout: $this->getIntOrNull('mail_smtp_timeout'),
            sesRegion: $this->getStringOrNull('mail_ses_region'),
            sesAccessKeyId: $this->getStringOrNull('mail_ses_access_key_id'),
            hasSesSecretAccessKey: $this->settingsService->get('mail_ses_secret_access_key', '') !== '',
            hasResendApiKey: $this->settingsService->get('mail_resend_api_key', '') !== '',
            quotaDailyLimit: $this->getIntOrNull('mail_quota_daily_limit'),
            quotaMonthlyLimit: $this->getIntOrNull('mail_quota_monthly_limit'),
            quotaWarningThreshold: $this->getIntOrNull('mail_quota_warning_threshold'),
        );
    }

    public function updateConfiguration(UpdateMailConfigurationDTO $dto): void
    {
        $this->settingsService->set('mail_enabled', $dto->enabled ? '1' : '0');
        $this->settingsService->set('mail_driver', $dto->driver);
        $this->settingsService->set('mail_from_address', $dto->fromAddress);
        $this->settingsService->set('mail_from_name', $dto->fromName);

        if ($dto->smtpHost !== null) {
            $this->settingsService->set('mail_smtp_host', $dto->smtpHost);
        }
        if ($dto->smtpPort !== null) {
            $this->settingsService->set('mail_smtp_port', (string) $dto->smtpPort);
        }
        if ($dto->smtpUsername !== null) {
            $this->settingsService->set('mail_smtp_username', $dto->smtpUsername);
        }
        if ($dto->smtpPassword !== null && $dto->smtpPassword !== '') {
            $this->settingsService->setEncrypted('mail_smtp_password', $dto->smtpPassword);
        }
        if ($dto->smtpEncryption !== null) {
            $this->settingsService->set('mail_smtp_encryption', $dto->smtpEncryption);
        }
        if ($dto->smtpTimeout !== null) {
            $this->settingsService->set('mail_smtp_timeout', (string) $dto->smtpTimeout);
        }

        if ($dto->sesRegion !== null) {
            $this->settingsService->set('mail_ses_region', $dto->sesRegion);
        }
        if ($dto->sesAccessKeyId !== null) {
            $this->settingsService->set('mail_ses_access_key_id', $dto->sesAccessKeyId);
        }
        if ($dto->sesSecretAccessKey !== null && $dto->sesSecretAccessKey !== '') {
            $this->settingsService->setEncrypted('mail_ses_secret_access_key', $dto->sesSecretAccessKey);
        }

        if ($dto->resendApiKey !== null && $dto->resendApiKey !== '') {
            $this->settingsService->setEncrypted('mail_resend_api_key', $dto->resendApiKey);
        }

        if ($dto->quotaDailyLimit !== null) {
            $this->settingsService->set('mail_quota_daily_limit', (string) $dto->quotaDailyLimit);
        }
        if ($dto->quotaMonthlyLimit !== null) {
            $this->settingsService->set('mail_quota_monthly_limit', (string) $dto->quotaMonthlyLimit);
        }
        if ($dto->quotaWarningThreshold !== null) {
            $this->settingsService->set('mail_quota_warning_threshold', (string) $dto->quotaWarningThreshold);
        }

        event(new MailConfigurationUpdated($dto->driver));
    }

    public function applyToRuntime(): void
    {
        $server = $this->serverConfiguration();
        // Read first: when it cannot be, what is in use stays as it is
        $driver = (string) $this->settingsService->get('mail_driver');

        // Always over the server's: caching the configuration keeps it with the panel's choices applied,
        // and without this one taken back would go on until the next deployment (core#1129)
        foreach ($server as $key => $value) {
            Config::set($key, $value);
        }

        if ($driver === '') {
            return;
        }

        Config::set('mail.default', $driver);

        $fromAddress = (string) $this->settingsService->get('mail_from_address', '');
        $fromName = (string) $this->settingsService->get('mail_from_name', '');

        if ($fromAddress !== '') {
            Config::set('mail.from.address', $fromAddress);
            // Without a sender name of its own, mail is signed with the site name
            Config::set('mail.from.name', $fromName !== '' ? $fromName : $this->siteBranding->siteName());
        }

        if ($driver === 'smtp') {
            $this->applySmtpConfig();
        }

        if ($driver === 'ses') {
            $this->applySesConfig();
        }

        if ($driver === 'resend') {
            $this->applyResendConfig();
        }
    }

    public function isMailEnabled(): bool
    {
        $value = $this->settingsService->get('mail_enabled');

        if ($value === null) {
            return true;
        }

        return $value === '1' || $value === 'true';
    }

    public function getActiveDriver(): MailDriver
    {
        $driver = (string) $this->settingsService->get('mail_driver', '');

        return MailDriver::from($driver !== '' ? $driver : $this->serverDriver());
    }

    public function serverDriver(): string
    {
        return (string) $this->serverConfiguration()['mail.default'];
    }

    public function serverHasResendKey(): bool
    {
        $server = $this->serverConfiguration();

        return filled($server['resend.api_key'] ?? $server['services.resend']['key'] ?? null);
    }

    /**
     * What the server is set up with, read before anything of the panel is written over it.
     *
     * @return array<string, mixed>
     */
    private function serverConfiguration(): array
    {
        $server = Config::get(self::SERVER_CONFIGURATION);

        if (! is_array($server)) {
            $server = [];

            foreach (self::SERVER_KEYS as $key) {
                $server[$key] = Config::get($key);
            }

            Config::set(self::SERVER_CONFIGURATION, $server);
        }

        return $server;
    }

    private function applySmtpConfig(): void
    {
        $host = $this->getStringOrNull('mail_smtp_host');
        if ($host !== null) {
            Config::set('mail.mailers.smtp.host', $host);
        }

        $port = $this->getIntOrNull('mail_smtp_port');
        if ($port !== null) {
            Config::set('mail.mailers.smtp.port', $port);
        }

        $username = $this->getStringOrNull('mail_smtp_username');
        if ($username !== null) {
            Config::set('mail.mailers.smtp.username', $username);
        }

        $password = $this->settingsService->getEncrypted('mail_smtp_password');
        if ($password !== null && $password !== '') {
            Config::set('mail.mailers.smtp.password', (string) $password);
        }

        $this->applySmtpEncryption($port);

        $timeout = $this->getIntOrNull('mail_smtp_timeout');
        if ($timeout !== null) {
            Config::set('mail.mailers.smtp.timeout', $timeout);
        }
    }

    /**
     * Laravel 13 no longer reads `encryption`: the scheme comes from `scheme`
     * (or port 465), and every other key of the mailer reaches Symfony as a DSN
     * option (`require_tls`). What each choice means: SmtpEncryption.
     */
    private function applySmtpEncryption(?int $port): void
    {
        $stored = $this->settingsService->get('mail_smtp_encryption');

        if ($stored === null) {
            return;
        }

        $port ??= (int) Config::get('mail.mailers.smtp.port');
        $encryption = SmtpEncryption::fromStored((string) $stored);

        Config::set('mail.mailers.smtp.scheme', $encryption->scheme($port));
        Config::set('mail.mailers.smtp.require_tls', $encryption->requiresStartTls($port));
    }

    private function applyResendConfig(): void
    {
        $apiKey = $this->settingsService->getEncrypted('mail_resend_api_key');
        if ($apiKey !== null && $apiKey !== '') {
            Config::set('services.resend.key', (string) $apiKey);
            // The one the package of Resend reads first
            Config::set('resend.api_key', (string) $apiKey);
        }
    }

    private function applySesConfig(): void
    {
        $region = $this->getStringOrNull('mail_ses_region');
        if ($region !== null) {
            Config::set('services.ses.region', $region);
        }

        $accessKeyId = $this->getStringOrNull('mail_ses_access_key_id');
        if ($accessKeyId !== null) {
            Config::set('services.ses.key', $accessKeyId);
        }

        $secretAccessKey = $this->settingsService->getEncrypted('mail_ses_secret_access_key');
        if ($secretAccessKey !== null && $secretAccessKey !== '') {
            Config::set('services.ses.secret', (string) $secretAccessKey);
        }
    }

    private function getStringOrNull(string $key): ?string
    {
        $value = $this->settingsService->get($key);

        if ($value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }

    private function getIntOrNull(string $key): ?int
    {
        $value = $this->settingsService->get($key);

        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }
}
