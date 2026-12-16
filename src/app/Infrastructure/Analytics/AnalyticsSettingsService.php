<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics;

use App\Application\Analytics\DTOs\AnalyticsSettingsDTO;
use App\Application\Analytics\Services\AnalyticsSettingsServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Analytics\ValueObjects\AnalyticsPathPattern;
use Throwable;

/**
 * The «Analítica» settings in the `settings` table (core#942). The switch is off until somebody
 * turns it on; the heatmap list is the installation's until the page saves one (even empty).
 *
 * Bound `scoped`: read once per request or queued job (a failure too), and what save() stores is
 * what the rest of the request reads.
 */
final class AnalyticsSettingsService implements AnalyticsSettingsServiceInterface
{
    private AnalyticsSettingsDTO|Throwable|null $read = null;

    public function __construct(
        private readonly SettingsServiceInterface $settings,
    ) {}

    public function current(): AnalyticsSettingsDTO
    {
        if ($this->read === null) {
            try {
                $this->read = $this->stored();
            } catch (Throwable $e) {
                $this->read = $e;
            }
        }

        if ($this->read instanceof Throwable) {
            throw $this->read;
        }

        return $this->read;
    }

    private function stored(): AnalyticsSettingsDTO
    {
        $paths = $this->settings->get(self::HEATMAP_PATHS_KEY);

        return new AnalyticsSettingsDTO(
            enabled: $this->settings->get(self::ENABLED_KEY) === '1',
            measurePanel: $this->settings->get(self::MEASURE_PANEL_KEY, '1') !== '0',
            heatmapPaths: is_string($paths) ? $this->paths($paths) : null,
            captureErrors: $this->settings->get(self::CAPTURE_ERRORS_KEY, '1') !== '0',
        );
    }

    public function save(AnalyticsSettingsDTO $settings): void
    {
        $this->settings->set(self::ENABLED_KEY, $settings->enabled ? '1' : '0');
        $this->settings->set(self::MEASURE_PANEL_KEY, $settings->measurePanel ? '1' : '0');
        $this->settings->set(self::CAPTURE_ERRORS_KEY, $settings->captureErrors ? '1' : '0');

        if ($settings->heatmapPaths !== null) {
            $this->settings->set(self::HEATMAP_PATHS_KEY, implode("\n", $this->paths(implode("\n", $settings->heatmapPaths))));
        }

        $this->read = null;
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
