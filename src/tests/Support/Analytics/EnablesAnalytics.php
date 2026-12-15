<?php

declare(strict_types=1);

namespace Tests\Support\Analytics;

use App\Application\Analytics\DTOs\AnalyticsSettingsDTO;
use App\Application\Analytics\Services\AnalyticsSettingsServiceInterface;

/**
 * Turns usage analytics on for a test (core#942): an example Umami installation and the panel's
 * switch on.
 */
trait EnablesAnalytics
{
    public const string ANALYTICS_SCRIPT_URL = 'https://umami.example.org/script.js';

    public const string ANALYTICS_WEBSITE_ID = '11111111-2222-4333-8444-555555555555';

    public const string ANALYTICS_PANEL_WEBSITE_ID = '66666666-7777-4888-9999-aaaaaaaaaaaa';

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function installAnalytics(array $overrides = []): void
    {
        config(array_merge([
            'app.url' => 'https://example.test',
            'analytics.script_url' => self::ANALYTICS_SCRIPT_URL,
            'analytics.website_id' => self::ANALYTICS_WEBSITE_ID,
            'analytics.panel_website_id' => self::ANALYTICS_PANEL_WEBSITE_ID,
            'analytics.host_url' => null,
            'analytics.heatmap_paths' => null,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function enableAnalytics(array $overrides = [], bool $measurePanel = true): void
    {
        $this->installAnalytics($overrides);
        $this->switchAnalytics(true, $measurePanel);
    }

    protected function switchAnalytics(bool $enabled, bool $measurePanel = true): void
    {
        // Through the service, so what the rest of the test reads is what was just saved
        app(AnalyticsSettingsServiceInterface::class)->save(new AnalyticsSettingsDTO(
            enabled: $enabled,
            measurePanel: $measurePanel,
        ));
    }
}
