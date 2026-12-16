<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics;

use App\Application\Analytics\DTOs\AnalyticsInstallationDTO;
use App\Application\Analytics\DTOs\AnalyticsSettingsDTO;
use App\Application\Analytics\Services\AnalyticsConfigurationInterface;
use App\Application\Analytics\Services\AnalyticsSettingsServiceInterface;
use App\Domain\Analytics\ValueObjects\AnalyticsPathPattern;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Cache;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Usage analytics from `config/analytics.php` and the «Analítica» settings (core#942). Every
 * address must be https, without user, query or fragment, and the websites UUIDs; anything else
 * keeps it off. Settings that cannot be read count as off.
 *
 * Bound `scoped`, like its settings service, which reads the settings once per request or
 * queued job: the security policy, the shared prop and the panel all ask.
 */
final readonly class ConfiguredAnalytics implements AnalyticsConfigurationInterface
{
    public const string WARNING_PREFIX = 'analytics:warned:';

    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    private const string HOST = '/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D';

    private const string PATH = '#^(?:/[A-Za-z0-9._~-]+)*/?$#D';

    private DailyWarnings $warnings;

    public function __construct(
        private Repository $config,
        private AnalyticsSettingsServiceInterface $settings,
        private AnalyticsHeatmapRule $heatmapRule,
        private LoggerInterface $logger,
    ) {
        $this->warnings = new DailyWarnings(self::WARNING_PREFIX, static fn () => Cache::store());
    }

    public function installation(): ?AnalyticsInstallationDTO
    {
        $scriptUrl = $this->string('script_url');
        $websiteId = $this->uuid('website_id');
        $panelWebsiteId = $this->string('panel_website_id');
        $hostUrl = $this->string('host_url');

        if ($scriptUrl === null || $websiteId === null
            || ! $this->isHttpsUrl($scriptUrl) || ! str_ends_with((string) parse_url($scriptUrl, PHP_URL_PATH), '.js')) {
            return null;
        }

        if ($panelWebsiteId !== null && $this->uuid('panel_website_id') === null) {
            return null;
        }

        if ($hostUrl !== null && ! $this->isHttpsUrl($hostUrl)) {
            return null;
        }

        return new AnalyticsInstallationDTO(
            scriptUrl: $scriptUrl,
            websiteId: $websiteId,
            panelWebsiteId: $panelWebsiteId === null ? null : strtolower($panelWebsiteId),
            hostUrl: rtrim($hostUrl ?? substr($scriptUrl, 0, (int) strrpos($scriptUrl, '/')), '/'),
        );
    }

    public function isIncomplete(): bool
    {
        foreach (['script_url', 'website_id', 'panel_website_id', 'host_url', 'heatmap_paths'] as $key) {
            if ($this->string($key) !== null) {
                return ! $this->installation() instanceof AnalyticsInstallationDTO;
            }
        }

        return false;
    }

    public function enabled(): bool
    {
        return $this->site() instanceof AnalyticsInstallationDTO;
    }

    public function site(): ?AnalyticsInstallationDTO
    {
        $installation = $this->installation();

        return $installation instanceof AnalyticsInstallationDTO && $this->settings()?->enabled === true
            ? $installation
            : null;
    }

    public function measuresPanel(): bool
    {
        $installation = $this->installation();
        if (! $installation instanceof AnalyticsInstallationDTO || $installation->panelWebsiteId === null) {
            return false;
        }

        $settings = $this->settings();

        return $settings?->enabled === true && $settings->measurePanel;
    }

    public function capturesErrors(bool $panel): bool
    {
        $measured = $panel ? $this->measuresPanel() : $this->enabled();

        return $measured && $this->settings()?->captureErrors === true;
    }

    public function heatmapPaths(): array
    {
        $installation = $this->installation();
        $settings = $this->settings();
        if (! $installation instanceof AnalyticsInstallationDTO || $settings?->enabled !== true) {
            return [];
        }

        $fromEnvironment = $settings->heatmapPaths === null;
        $patterns = AnalyticsPathPattern::listFrom($settings->heatmapPaths ?? ($this->string('heatmap_paths') ?? ''));

        // Umami's recorder keeps whole addresses: a page that names somebody never gets it
        return array_values(array_filter($patterns, function (AnalyticsPathPattern $pattern) use ($fromEnvironment): bool {
            $refusal = $this->heatmapRule->refusal($pattern);
            if ($refusal === null) {
                return true;
            }

            $this->warnings->warn(
                'heatmap|'.$pattern->toString(),
                'A heatmap page is left out: it may name somebody or something secret.',
                // Never the pattern itself: it may carry a token. A short hash tells two apart
                ['pattern_hash' => substr(sha1($pattern->toString()), 0, 12), 'reason' => $refusal, 'source' => $fromEnvironment ? 'environment' : 'settings'],
            );

            return false;
        }));
    }

    public function scriptSource(bool $panel): ?string
    {
        return $this->measured($panel)?->scriptOrigin();
    }

    public function connectSource(bool $panel): ?string
    {
        return $this->measured($panel)?->hostOrigin();
    }

    private function measured(bool $panel): ?AnalyticsInstallationDTO
    {
        if ($panel) {
            return $this->measuresPanel() ? $this->installation() : null;
        }

        return $this->site();
    }

    /**
     * The stored settings, or null when they cannot be read (off).
     */
    private function settings(): ?AnalyticsSettingsDTO
    {
        try {
            return $this->settings->current();
        } catch (Throwable $e) {
            $this->logger->warning('Analytics settings unreadable; usage analytics stays off', ['exception' => $e::class]);

            return null;
        }
    }

    /**
     * An https address; plain http only for a Umami on this machine while developing.
     */
    private function isHttpsUrl(string $url): bool
    {
        $parts = parse_url($url);
        $scheme = is_array($parts) ? ($parts['scheme'] ?? null) : null;
        $localHttp = $scheme === 'http'
            && $this->config->get('app.env') === 'local'
            && in_array(strtolower((string) ($parts['host'] ?? '')), ['localhost', '127.0.0.1'], true);

        if (! is_array($parts) || ($scheme !== 'https' && ! $localHttp)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || str_contains($url, '?') || str_contains($url, '#')) {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));

        return preg_match(self::HOST, $host) === 1
            && preg_match(self::PATH, (string) ($parts['path'] ?? '')) === 1;
    }

    private function uuid(string $key): ?string
    {
        $value = $this->string($key);
        $value = $value === null ? null : strtolower($value);

        return $value !== null && preg_match(self::UUID, $value) === 1 ? $value : null;
    }

    private function string(string $key): ?string
    {
        $value = $this->config->get('analytics.'.$key);
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
