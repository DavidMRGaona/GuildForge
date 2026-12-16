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

    /**
     * The stored settings. Throws when they cannot be read: callers treat that as off.
     */
    public function current(): AnalyticsSettingsDTO;

    public function save(AnalyticsSettingsDTO $settings): void;
}
