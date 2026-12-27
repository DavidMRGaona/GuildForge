<?php

declare(strict_types=1);

namespace App\Infrastructure\Modules\Listeners;

use App\Application\Analytics\Services\AnalyticsSettingsServiceInterface;
use App\Application\Legal\Services\SharedPolicyAssemblyInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Enums\PrivacyPolicyMode;
use App\Infrastructure\Legal\Jobs\ReviewAppliedPolicyJob;
use App\Infrastructure\Legal\PrivacyPolicyKeys;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asks for a check of the applied privacy policy when something it talks about changes (core#1287): a module, or what
 * the site measures of its use. Nothing for a site that shows its own text.
 */
final readonly class ReviewAppliedPolicyOnSiteChange
{
    /** The ones that decide what the policy says. The data of the tool are labels, filled in when the page is shown */
    private const array MEASUREMENT = [
        AnalyticsSettingsServiceInterface::ENABLED_KEY,
        AnalyticsSettingsServiceInterface::MEASURE_PANEL_KEY,
        AnalyticsSettingsServiceInterface::CAPTURE_ERRORS_KEY,
        AnalyticsSettingsServiceInterface::HEATMAP_PATHS_KEY,
    ];

    public function __construct(
        private SettingsServiceInterface $settings,
        private SharedPolicyAssemblyInterface $assemblies,
    ) {}

    public function handle(object $event): void
    {
        try {
            if ($this->settings->get(PrivacyPolicyKeys::MODE) === PrivacyPolicyMode::Assembled->value) {
                ReviewAppliedPolicyJob::ask();
            }
        } catch (Throwable $exception) {
            // Never stops what was being changed: the daily check comes all the same
            Log::warning('A check of the applied privacy policy could not be asked for', ['exception' => $exception::class]);
        }
    }

    public function settingChanged(SettingModel $setting): void
    {
        if (in_array($setting->key, self::MEASUREMENT, true)) {
            $this->assemblies->forget();
            $this->handle($setting);
        }
    }
}
