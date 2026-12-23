<?php

declare(strict_types=1);

namespace App\Infrastructure\Privacy;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use App\Domain\Privacy\ValueObjects\RetentionSetting;
use App\Infrastructure\Support\DailyWarnings;
use Throwable;

/**
 * Reads the retention periods from the settings row on every call (core#1056), so a job always
 * decides on what is stored now. Fails closed: whatever goes wrong throws
 * RetentionPolicyUnavailableException without its cause and warns once a day, by reason only.
 */
final readonly class RetentionPolicy implements RetentionPolicyInterface
{
    public const string WARNING_PREFIX = 'privacy:warned:';

    public const string WARNING_MESSAGE = 'The retention policy could not be read';

    public function __construct(
        private RetentionSettingsStore $store,
        private DailyWarnings $warnings,
    ) {}

    public function period(RetentionPeriodKey $key): ?RetentionPeriod
    {
        return $this->setting($key)->period($key);
    }

    public function guestAnonymization(): ?RetentionPeriod
    {
        return $this->period(RetentionPeriodKey::GuestAnonymization);
    }

    public function accountInactivity(): ?RetentionPeriod
    {
        return $this->period(RetentionPeriodKey::AccountInactivity);
    }

    public function inactivityNotice(): RetentionPeriod
    {
        return $this->required(RetentionPeriodKey::InactivityNotice);
    }

    public function deletionGrace(): RetentionPeriod
    {
        return $this->required(RetentionPeriodKey::DeletionGrace);
    }

    public function formerMembers(): RetentionPeriod
    {
        // Off on purpose: no failure, so nothing is warned
        return $this->period(RetentionPeriodKey::FormerMembers) ?? throw RetentionPolicyUnavailableException::switchedOff();
    }

    private function required(RetentionPeriodKey $key): RetentionPeriod
    {
        // The store never reads these as switched off; checked again rather than trusted
        return $this->period($key) ?? throw RetentionPolicyUnavailableException::malformed();
    }

    private function setting(RetentionPeriodKey $key): RetentionSetting
    {
        try {
            $settings = $this->store->read();
        } catch (RetentionPolicyUnavailableException) {
            $this->warnings->warn('malformed', self::WARNING_MESSAGE, ['reason' => 'malformed']);

            throw RetentionPolicyUnavailableException::malformed();
        } catch (Throwable $exception) {
            $this->warnings->warn('unreadable', self::WARNING_MESSAGE, ['reason' => 'unreadable', 'exception' => $exception::class]);

            throw RetentionPolicyUnavailableException::unreadable();
        }

        return $settings[$key->value];
    }
}
