<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics;

use App\Application\Analytics\DTOs\AnalyticsInstallationDTO;
use App\Application\Analytics\DTOs\AnalyticsVisitorDTO;
use App\Application\Analytics\Services\AnalyticsConfigurationInterface;
use App\Application\Analytics\Services\AnalyticsVisitorInterface;
use App\Application\Analytics\Services\UsageEventCatalogInterface;
use App\Domain\Analytics\ValueObjects\AnalyticsPathPattern;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * What the browser's tracker needs (core#942): the site's shared prop `analytics` and the panel's
 * script. Null, so nothing loads, while analytics is off, the browser asks not to be tracked, an
 * impersonation is active, the page is excluded, or anything fails.
 */
final readonly class AnalyticsBrowserConfig
{
    public function __construct(
        private AnalyticsConfigurationInterface $configuration,
        private AnalyticsVisitorInterface $visitor,
        private AnalyticsExclusions $exclusions,
        private ClassModuleOwner $owners,
        private UsageEventCatalogInterface $catalog,
        private LoggerInterface $logger,
    ) {}

    /**
     * @return array{scriptUrl: string, hostUrl: string, websiteId: string, domain: string, pseudonym: string|null, audience: string, recorderUrl: string|null, captureErrors: bool, excludedPaths: list<string>, groupedPaths: list<string>, events: object}|null
     */
    public function forSite(Request $request): ?array
    {
        try {
            $site = $this->configuration->site();
            if (! $site instanceof AnalyticsInstallationDTO || $this->exclusions->excludes($request)) {
                return null;
            }

            $visitor = $this->visitor->current($request);
            if (! $visitor instanceof AnalyticsVisitorDTO) {
                return null;
            }

            $heatmap = AnalyticsPathPattern::anyMatches($this->configuration->heatmapPaths(), '/'.ltrim($request->path(), '/'));

            return [
                'scriptUrl' => $site->scriptUrl,
                'hostUrl' => $site->hostUrl,
                'websiteId' => $site->websiteId,
                'domain' => $this->domain(),
                'pseudonym' => $visitor->pseudonym,
                'audience' => $visitor->audience->value,
                'recorderUrl' => $heatmap ? $site->recorderUrl() : null,
                'captureErrors' => $this->configuration->capturesErrors(false),
                'excludedPaths' => $this->exclusions->browserPatterns(),
                'groupedPaths' => AnalyticsExclusions::GROUPED_PATHS,
                'events' => $this->browserEvents(),
            ];
        } catch (Throwable $e) {
            $this->logger->warning('Analytics unavailable for this page', ['exception' => $e::class]);

            return null;
        }
    }

    /**
     * The panel's page: its address as the route writes it (`/admin/events/{record}/edit`, never a
     * record), the Filament page or resource that answers it and the module it belongs to.
     *
     * @return array{scriptUrl: string, hostUrl: string, websiteId: string, domain: string, pseudonym: string|null, audience: string, captureErrors: bool, url: string, page: string, module: string, events: object}|null
     */
    public function forPanel(Request $request): ?array
    {
        try {
            $installation = $this->configuration->installation();
            $route = $request->route();
            if (! $this->configuration->measuresPanel()
                || ! $installation instanceof AnalyticsInstallationDTO
                || $installation->panelWebsiteId === null
                || ! $route instanceof Route) {
                return null;
            }

            $visitor = $this->visitor->current($request);
            if (! $visitor instanceof AnalyticsVisitorDTO) {
                return null;
            }

            $class = $this->controllerClass($route);

            return [
                'scriptUrl' => $installation->scriptUrl,
                'hostUrl' => $installation->hostUrl,
                'websiteId' => $installation->panelWebsiteId,
                'domain' => $this->domain(),
                'pseudonym' => $visitor->pseudonym,
                'audience' => $visitor->audience->value,
                'captureErrors' => $this->configuration->capturesErrors(true),
                'url' => '/'.ltrim($route->uri(), '/'),
                'page' => $class === null ? (string) ($route->getName() ?? 'panel') : self::panelPageName($class),
                'module' => $class === null ? 'core' : $this->moduleOf($class),
                'events' => $this->browserEvents(),
            ];
        } catch (Throwable $e) {
            $this->logger->warning('Analytics unavailable for this panel page', ['exception' => $e::class]);

            return null;
        }
    }

    /**
     * A stable name for a panel page: `EventResource/EditEvent` for a resource's page, the class's
     * own name for a page of its own (`SiteSettings`).
     */
    public static function panelPageName(string $class): string
    {
        $parts = explode('\\', $class);
        $short = end($parts);

        foreach ($parts as $index => $part) {
            if (str_ends_with($part, 'Resource') && ($parts[$index + 1] ?? null) === 'Pages') {
                return $part.'/'.$short;
            }
        }

        return $short;
    }

    private function controllerClass(Route $route): ?string
    {
        $class = $route->getControllerClass();

        return is_string($class) && $class !== '' ? ltrim($class, '\\') : null;
    }

    /**
     * The usage events the browser may send (core#943), as JSON objects even when empty: the
     * tracker reads them by name and key.
     */
    private function browserEvents(): object
    {
        return (object) array_map(
            static fn (array $properties): object => (object) array_map(
                static fn (array $property): object => (object) $property,
                $properties,
            ),
            $this->catalog->forBrowser(),
        );
    }

    private function moduleOf(string $class): string
    {
        return $this->owners->moduleOf($class);
    }

    private function domain(): string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return is_string($host) ? strtolower($host) : '';
    }
}
