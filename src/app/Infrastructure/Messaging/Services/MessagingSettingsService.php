<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Messaging\Enums\MessagingOpenTo;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class MessagingSettingsService implements MessagingSettingsServiceInterface
{
    public function __construct(
        private SettingsServiceInterface $settings,
        private LoggerInterface $logger,
    ) {}

    public function openTo(): MessagingOpenTo
    {
        try {
            return MessagingOpenTo::fromStored($this->settings->get(self::SETTING_KEY));
        } catch (Throwable $e) {
            $this->logger->warning('Messaging setting unreadable; free conversations stay closed', ['exception' => $e::class]);

            return MessagingOpenTo::Off;
        }
    }

    public function save(MessagingOpenTo $openTo): void
    {
        $this->settings->set(self::SETTING_KEY, $openTo->value);
    }
}
