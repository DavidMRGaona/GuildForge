<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics\Usage;

use App\Domain\Analytics\ValueObjects\AnalyticsPathPattern;
use App\Infrastructure\Analytics\AnalyticsExclusions;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Throwable;

/**
 * The address of a page as usage events carry it (core#943), with the browser's rules (core#942,
 * resources/js/utils/analytics/paths.ts): no query or fragment, nothing for a page never measured,
 * a grouped page as its pattern (`/miembros/*`), any segment that looks like an id or a token
 * (digits alone too) as `*`; a panel page as its route (`/admin/events/{record}/edit`). Also the
 * check the publisher makes again on whatever address an event comes with.
 */
final readonly class UsagePagePath
{
    /** The address of events recorded away from a measured page: one per module */
    public const string FIXED_PREFIX = '/_server/';

    /** Umami keeps at most 500 characters of an address */
    public const int MAX_LENGTH = 500;

    private const string DEFAULT_PANEL_PATH = 'admin';

    private const string FIXED = '#^/_server/[a-z0-9]+(?:-[a-z0-9]+)*$#D';

    /** A segment once cleaned: words, `*`, or a route parameter of a panel address */
    private const string SEGMENT = '/^(?:\*|\{[A-Za-z_][A-Za-z0-9_]*\??\}|[\p{L}\p{N}_.~-]+)$/uD';

    public function __construct(
        private AnalyticsExclusions $exclusions,
        private Router $router,
    ) {}

    public static function fixed(string $module): string
    {
        return self::FIXED_PREFIX.$module;
    }

    /**
     * The clean address of a site page; null when it is never measured. $request is the request
     * for that very page when there is one (its route name and marks count too); otherwise the
     * page's route is looked up.
     */
    public function site(string $path, ?Request $request = null): ?string
    {
        $path = self::normalise($path);
        if ($path === null || $this->excluded($path, $request)) {
            return null;
        }

        foreach (AnalyticsExclusions::GROUPED_PATHS as $grouped) {
            $pattern = AnalyticsPathPattern::tryFrom($grouped);
            if ($pattern instanceof AnalyticsPathPattern && $pattern->matches($path)) {
                return $grouped;
            }
        }

        $clean = implode('/', array_map(
            static fn (string $segment): string => $segment !== '' && AnalyticsPathPattern::looksLikeIdentifier($segment) ? '*' : $segment,
            explode('/', $path),
        ));

        return self::isClean($clean) ? $clean : null;
    }

    /**
     * A panel page's route as Laravel writes it, never a record; the panel's root when no route answers.
     */
    public function panel(string $path): string
    {
        $root = '/'.trim(self::panelPath(), '/');

        try {
            $uri = '/'.ltrim($this->router->getRoutes()->match(Request::create($path))->uri(), '/');
            if (($uri === $root || str_starts_with($uri, $root.'/')) && self::isClean($uri)) {
                return $uri;
            }
        } catch (Throwable) {
            // No route answers that page
        }

        return $root;
    }

    /**
     * A panel route's address as Laravel writes it, by its name.
     */
    public function panelRoute(string $routeName): ?string
    {
        $route = $this->router->getRoutes()->getByName($routeName);
        $uri = $route instanceof Route ? '/'.ltrim($route->uri(), '/') : null;

        return $uri !== null && self::isClean($uri) ? $uri : null;
    }

    /**
     * Whether the request itself is never measured: its path, its route's name or the mark a page
     * sets (AnalyticsExclusions::exclude()).
     */
    public function excludesRequest(Request $request): bool
    {
        return $this->exclusions->excludes($request);
    }

    public static function isPanel(string $path): bool
    {
        $base = '/'.trim(self::panelPath(), '/');

        return $path === $base || str_starts_with($path, $base.'/');
    }

    /**
     * Whether an address is one an event may carry: a module's fixed one, or a clean path (no
     * query, fragment or encoded characters, no id or token, nothing never measured, a grouped
     * page only as its pattern).
     */
    public static function isClean(string $url): bool
    {
        if (preg_match(self::FIXED, $url) === 1) {
            return true;
        }

        if ($url === '/') {
            return true;
        }

        if (strlen($url) > self::MAX_LENGTH || ! str_starts_with($url, '/') || str_ends_with($url, '/')) {
            return false;
        }

        foreach (explode('/', substr($url, 1)) as $segment) {
            if (preg_match(self::SEGMENT, $segment) !== 1 || ($segment !== '*' && AnalyticsPathPattern::looksLikeIdentifier($segment))) {
                return false;
            }
        }

        foreach (AnalyticsExclusions::PATHS as $excluded) {
            $pattern = AnalyticsPathPattern::tryFrom($excluded);
            if ($pattern instanceof AnalyticsPathPattern && $pattern->matches($url)) {
                return false;
            }
        }

        foreach (AnalyticsExclusions::GROUPED_PATHS as $grouped) {
            $pattern = AnalyticsPathPattern::tryFrom($grouped);
            if ($pattern instanceof AnalyticsPathPattern && $url !== $grouped && $pattern->matches($url)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The path of an address of this site (decoded, no query, no trailing slash); null for one
     * that cannot be read.
     */
    public static function normalise(string $path): ?string
    {
        $path = parse_url('/'.ltrim($path, '/'), PHP_URL_PATH);
        if (! is_string($path)) {
            return null;
        }

        $path = rawurldecode($path);
        if (! mb_check_encoding($path, 'UTF-8')) {
            return null;
        }

        $path = rtrim($path, '/');

        return $path === '' ? '/' : $path;
    }

    private static function panelPath(): string
    {
        try {
            return Filament::getDefaultPanel()->getPath();
        } catch (Throwable) {
            return self::DEFAULT_PANEL_PATH;
        }
    }

    private function excluded(string $path, ?Request $request): bool
    {
        if (! $request instanceof Request) {
            $request = Request::create($path);
            try {
                $route = $this->router->getRoutes()->match($request);
                $request->setRouteResolver(static fn (): Route => $route);
            } catch (Throwable) {
                // No route: only the excluded paths count
            }
        }

        return $this->exclusions->excludes($request);
    }
}
