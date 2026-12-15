<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics;

use App\Application\Analytics\DTOs\AnalyticsSettingsDTO;
use App\Application\Analytics\Services\AnalyticsSettingsServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Analytics\ValueObjects\AnalyticsPathPattern;

/**
 * The «Analítica» settings in the `settings` table (core#942). The switch is off until somebody
 * turns it on; the heatmap list is the installation's until the page saves one (even empty).
 */
final readonly class AnalyticsSettingsService implements AnalyticsSettingsServiceInterface
{
    public function __construct(
        private SettingsServiceInterface $settings,
    ) {}

    public function current(): AnalyticsSettingsDTO
    {
        $paths = $this->settings->get(self::HEATMAP_PATHS_KEY);

        return new AnalyticsSettingsDTO(
            enabled: $this->settings->get(self::ENABLED_KEY) === '1',
            measurePanel: $this->settings->get(self::MEASURE_PANEL_KEY, '1') !== '0',
            heatmapPaths: is_string($paths) ? $this->paths($paths) : null,
        );
    }

    public function save(AnalyticsSettingsDTO $settings): void
    {
        $this->settings->set(self::ENABLED_KEY, $settings->enabled ? '1' : '0');
        $this->settings->set(self::MEASURE_PANEL_KEY, $settings->measurePanel ? '1' : '0');

        if ($settings->heatmapPaths !== null) {
            $this->settings->set(self::HEATMAP_PATHS_KEY, implode("\n", $this->paths(implode("\n", $settings->heatmapPaths))));
        }
    }

    /**
     * @return list<string>
     */
    private function paths(string $value): array
    {
        return array_map(
            static fn (AnalyticsPathPattern $pattern): string => $pattern->toString(),
            AnalyticsPathPattern::listFrom($value),
        );
    }
}
