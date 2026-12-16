<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics\Usage;

use App\Application\Analytics\DTOs\AnalyticsVisitorDTO;
use App\Application\Analytics\DTOs\UsageActorDTO;
use App\Application\Analytics\Services\AnalyticsVisitorInterface;
use App\Domain\Analytics\Enums\UsageOrigin;
use App\Domain\Analytics\ValueObjects\AnalyticsPathPattern;
use App\Infrastructure\Analytics\AnalyticsExclusions;
use Filament\Facades\Filament;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Livewire\Livewire;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Who the current request is, for usage events (core#943): the visitor the browser's tracker is
 * measured as (pseudonym and audience, core#942), whether it came from the panel and the page's
 * clean address. A request nothing may be measured for (off, «do not track», impersonating) is
 * untracked; outside a request (a job, a command) it is the system.
 *
 * The page is the one the request was made from: Livewire's calls carry the page they were made
 * on. A panel page is written as its route (`/admin/events/{record}/edit`), like the panel's
 * tracker; a site page with the browser's rules (no query, groups, ids and tokens as `*`); a page
 * that is never measured gives no address, and the event gets its module's fixed one.
 */
final readonly class RequestUsageActor
{
    private const string DEFAULT_PANEL_PATH = 'admin';

    public function __construct(
        private Container $container,
        private AnalyticsVisitorInterface $visitor,
        private AnalyticsExclusions $exclusions,
        private Router $router,
        private LoggerInterface $logger,
    ) {}

    public function current(): UsageActorDTO
    {
        try {
            /** @var Request $request */
            $request = $this->container->make('request');
            if (! $request->route() instanceof Route) {
                return UsageActorDTO::system();
            }

            $visitor = $this->visitor->current($request);
            if (! $visitor instanceof AnalyticsVisitorDTO) {
                return UsageActorDTO::untracked();
            }

            $path = $this->pagePath($request);
            $panel = $this->isPanel($path) || $this->servingPanel();

            return UsageActorDTO::measured(
                pseudonym: $visitor->pseudonym,
                audience: $visitor->audience->value,
                origin: $panel ? UsageOrigin::Staff : UsageOrigin::Person,
                panel: $panel,
                url: $panel ? $this->panelAddress($path) : $this->siteAddress($request, $path),
            );
        } catch (Throwable $e) {
            $this->logger->warning('Usage analytics could not tell who the request is; nothing recorded for it', ['exception' => $e::class]);

            return UsageActorDTO::untracked();
        }
    }

    /**
     * The path of the page the request was made from, without query, with a leading slash.
     */
    private function pagePath(Request $request): string
    {
        $path = Livewire::isLivewireRequest() ? (string) Livewire::originalPath() : $request->path();
        $path = (string) parse_url('/'.ltrim($path, '/'), PHP_URL_PATH);

        return $path === '' ? '/' : $path;
    }

    private function isPanel(string $path): bool
    {
        $base = '/'.trim($this->panelPath(), '/');

        return $path === $base || str_starts_with($path, $base.'/');
    }

    private function servingPanel(): bool
    {
        try {
            return Filament::isServing();
        } catch (Throwable) {
            return false;
        }
    }

    private function panelPath(): string
    {
        try {
            return Filament::getDefaultPanel()->getPath();
        } catch (Throwable) {
            return self::DEFAULT_PANEL_PATH;
        }
    }

    /**
     * The panel's route as Laravel writes it, never a record; the panel's root when no route answers.
     */
    public function panelAddress(string $path): string
    {
        try {
            $route = $this->router->getRoutes()->match(Request::create($path));
            if (str_starts_with($route->uri(), trim($this->panelPath(), '/'))) {
                return '/'.ltrim($route->uri(), '/');
            }
        } catch (Throwable) {
            // No route answers that page
        }

        return '/'.trim($this->panelPath(), '/');
    }

    /**
     * A panel route's address as Laravel writes it (`/admin/events/{record}/edit`), by its name.
     */
    public function panelRouteAddress(string $routeName): ?string
    {
        $route = $this->router->getRoutes()->getByName($routeName);

        return $route instanceof Route ? '/'.ltrim($route->uri(), '/') : null;
    }

    /**
     * The site's page as the browser's tracker writes it; null for a page that is never measured.
     */
    private function siteAddress(Request $request, string $path): ?string
    {
        if (! Livewire::isLivewireRequest() && $this->exclusions->excludes($request)) {
            return null;
        }

        $path = rtrim(rawurldecode($path), '/');
        $path = $path === '' ? '/' : $path;

        foreach (AnalyticsExclusions::PATHS as $excluded) {
            $pattern = AnalyticsPathPattern::tryFrom($excluded);
            if ($pattern instanceof AnalyticsPathPattern && $pattern->matches($path)) {
                return null;
            }
        }

        foreach (AnalyticsExclusions::GROUPED_PATHS as $grouped) {
            $pattern = AnalyticsPathPattern::tryFrom($grouped);
            if ($pattern instanceof AnalyticsPathPattern && $pattern->matches($path)) {
                return $grouped;
            }
        }

        return implode('/', array_map(
            static fn (string $segment): string => $segment !== '' && AnalyticsPathPattern::looksLikeIdentifier($segment) ? '*' : $segment,
            explode('/', $path),
        ));
    }
}
