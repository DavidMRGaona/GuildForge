<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics;

use App\Application\Analytics\DTOs\AnalyticsSettingsDTO;
use App\Application\Analytics\Services\AnalyticsSettingsServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Analytics\ValueObjects\AnalyticsPathPattern;
use App\Domain\Analytics\ValueObjects\AnalyticsToolText;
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
            toolName: AnalyticsToolText::from($this->text(self::TOOL_NAME_KEY)),
            toolHostedIn: AnalyticsToolText::from($this->text(self::TOOL_HOSTED_IN_KEY)),
            toolProvider: AnalyticsToolText::from($this->text(self::TOOL_PROVIDER_KEY)),
            toolProviderOutsideEea: $this->settings->get(self::TOOL_PROVIDER_OUTSIDE_EEA_KEY) === '1',
            retentionMonths: $this->months($this->text(self::RETENTION_MONTHS_KEY)),
        );
    }

    public function save(AnalyticsSettingsDTO $settings): void
    {
        $this->settings->set(self::ENABLED_KEY, $settings->enabled ? '1' : '0');
        $this->settings->set(self::MEASURE_PANEL_KEY, $settings->measurePanel ? '1' : '0');
        $this->settings->set(self::CAPTURE_ERRORS_KEY, $settings->captureErrors ? '1' : '0');
        // Only what changes is written: a datum nobody filled in leaves no row, so saving the page stores nothing new
        $this->write(self::TOOL_NAME_KEY, AnalyticsToolText::from($settings->toolName) ?? '', '');
        $this->write(self::TOOL_HOSTED_IN_KEY, AnalyticsToolText::from($settings->toolHostedIn) ?? '', '');
        $this->write(self::TOOL_PROVIDER_KEY, AnalyticsToolText::from($settings->toolProvider) ?? '', '');
        $this->write(self::TOOL_PROVIDER_OUTSIDE_EEA_KEY, $settings->toolProviderOutsideEea ? '1' : '0', '0');
        $this->write(self::RETENTION_MONTHS_KEY, (string) $this->months((string) $settings->retentionMonths), (string) AnalyticsSettingsDTO::DEFAULT_RETENTION_MONTHS);

        if ($settings->heatmapPaths !== null) {
            $this->settings->set(self::HEATMAP_PATHS_KEY, implode("\n", $this->paths(implode("\n", $settings->heatmapPaths))));
        }

        $this->read = null;
    }

    /**
     * Writes the value unless it is what is already there (or, with nothing stored, the default).
     */
    private function write(string $key, string $value, string $default): void
    {
        $stored = $this->settings->get($key);

        if ((is_string($stored) ? $stored : $default) === $value) {
            return;
        }

        $this->settings->set($key, $value);
    }

    private function text(string $key): ?string
    {
        $value = $this->settings->get($key);

        return is_string($value) ? $value : null;
    }

    /**
     * Whole months from 1 to the maximum: anything else is the default.
     */
    private function months(?string $value): int
    {
        if ($value === null || preg_match('/^\d{1,3}$/', trim($value)) !== 1) {
            return AnalyticsSettingsDTO::DEFAULT_RETENTION_MONTHS;
        }

        $months = (int) $value;

        return $months >= 1 && $months <= AnalyticsSettingsDTO::MAX_RETENTION_MONTHS ? $months : AnalyticsSettingsDTO::DEFAULT_RETENTION_MONTHS;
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
