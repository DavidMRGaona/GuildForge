<?php

declare(strict_types=1);

namespace App\Application\Analytics\Services;

use App\Application\Analytics\DTOs\AnalyticsSettingsDTO;

/**
 * The «Analítica» page's settings (core#942).
 */
interface AnalyticsSettingsServiceInterface
{
    public const string ENABLED_KEY = 'analytics_enabled';

    public const string MEASURE_PANEL_KEY = 'analytics_measure_panel';

    public const string CAPTURE_ERRORS_KEY = 'analytics_capture_errors';

    public const string HEATMAP_PATHS_KEY = 'analytics_heatmap_paths';

    public const string TOOL_NAME_KEY = 'analytics_tool_name';

    public const string TOOL_HOSTED_IN_KEY = 'analytics_tool_hosted_in';

    public const string TOOL_PROVIDER_KEY = 'analytics_tool_provider';

    public const string TOOL_PROVIDER_OUTSIDE_EEA_KEY = 'analytics_tool_provider_outside_eea';

    public const string RETENTION_MONTHS_KEY = 'analytics_retention_months';

    /**
     * The stored settings. Throws when they cannot be read: callers treat that as off.
     */
    public function current(): AnalyticsSettingsDTO;

    public function save(AnalyticsSettingsDTO $settings): void;
}
