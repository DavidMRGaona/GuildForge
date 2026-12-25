<?php

declare(strict_types=1);

namespace App\Application\Analytics\DTOs;

/**
 * What the panel's «Analítica» page decides (core#942). The installation (environment) makes
 * measuring possible; these settings decide whether it is used.
 */
final readonly class AnalyticsSettingsDTO
{
    /** Months the tool keeps its data unless somebody says otherwise (the privacy policy says it, core#1306) */
    public const int DEFAULT_RETENTION_MONTHS = 25;

    public const int MAX_RETENTION_MONTHS = 120;

    /**
     * @param  list<string>|null  $heatmapPaths  Paths with a heatmap; null: the installation's default (`UMAMI_HEATMAP_PATHS`)
     */
    public function __construct(
        /** «Medir el uso del sitio»: off by default; off is the same as not configured */
        public bool $enabled = false,
        /** Whether the panel is measured too (needs the panel's website) */
        public bool $measurePanel = true,
        public ?array $heatmapPaths = null,
        /** «Registrar errores del navegador»: on by default, inside the switch above (core#954) */
        public bool $captureErrors = true,
        /** The tool's name, for the privacy policy (optional, plain text, AnalyticsToolText) */
        public ?string $toolName = null,
        /** Where it is hosted, for the privacy policy */
        public ?string $toolHostedIn = null,
        /** The provider that serves it, for the privacy policy */
        public ?string $toolProvider = null,
        /** Whether that provider may treat data outside the European Economic Area */
        public bool $toolProviderOutsideEea = false,
        /** Months the tool keeps its data: what the web does not delete, somebody schedules in the tool */
        public int $retentionMonths = self::DEFAULT_RETENTION_MONTHS,
    ) {}
}
