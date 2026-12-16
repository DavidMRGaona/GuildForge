<?php

declare(strict_types=1);

namespace App\Application\Analytics\DTOs;

/**
 * What the panel's «Analítica» page decides (core#942). The installation (environment) makes
 * measuring possible; these settings decide whether it is used.
 */
final readonly class AnalyticsSettingsDTO
{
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
    ) {}
}
