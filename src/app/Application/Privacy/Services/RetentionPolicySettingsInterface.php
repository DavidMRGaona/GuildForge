<?php

declare(strict_types=1);

namespace App\Application\Privacy\Services;

use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Exceptions\InvalidRetentionSettingException;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionSetting;

/**
 * Reading and changing the retention periods (core#1056), for the «Privacidad» page only. Modules
 * read the periods through RetentionPolicyInterface.
 */
interface RetentionPolicySettingsInterface
{
    /**
     * Every period in the order of RetentionPeriodKey, keyed by its value, as stored or by default.
     *
     * @return array<string, RetentionSetting>
     *
     * @throws RetentionPolicyUnavailableException
     */
    public function current(): array;

    /**
     * Saves the periods given (the others stay as they are) and records each one whose value in
     * force changed, with who changed it. Bounds are checked here; only the guest and inactivity
     * periods may be switched off, and switching one off needs `$disablingAccepted`. While a period
     * stays off, an amount sent for it is ignored. Never saves over a stored value it cannot read.
     *
     * @param  array<string, RetentionSetting>  $settings  keyed by RetentionPeriodKey value
     * @return list<RetentionPeriodKey> the periods whose value in force changed
     *
     * @throws InvalidRetentionSettingException
     * @throws RetentionPolicyUnavailableException
     */
    public function save(array $settings, string $actorId, bool $disablingAccepted): array;
}
