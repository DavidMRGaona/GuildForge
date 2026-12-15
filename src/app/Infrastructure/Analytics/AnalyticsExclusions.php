<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics;

use App\Domain\Analytics\ValueObjects\AnalyticsPathPattern;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

/**
 * What usage analytics never measures in the browser (core#942): private messages, account
 * settings, notices, signing in with a code, email verification, password resets, mail links
 * (they name the account), machine endpoints and any page marked as an error. One list on the
 * server, checked on every request and handed to the browser, whose tracker checks it again.
 */
final class AnalyticsExclusions
{
    /** A request attribute: this answer is an error page (4xx, 5xx) rendered as a page */
    public const string ATTRIBUTE = 'analytics.excluded';

    /** Route names never measured; `*` stands for the rest of the name */
    public const array ROUTE_NAMES = [
        'profile.*',
        'messages.*',
        'site-notifications.*',
        'web-push.*',
        'login.two-factor*',
        'verification.*',
        'password.*',
        'mail.*',
        'calendar.personal.*',
        'impersonation.*',
        'realtime.auth',
        'web-app.*',
    ];

    /** Paths never measured, whatever their route is called */
    public const array PATHS = [
        '/perfil',
        '/perfil/*',
        '/mensajes',
        '/mensajes/*',
        '/avisos',
        '/avisos/*',
        '/iniciar-sesion/verificacion',
        '/broadcasting/auth',
        '/sw.js',
        '/manifest.webmanifest',
        '/up',
    ];

    /** Paths measured as one page: a public profile is never told apart from another */
    public const array GROUPED_PATHS = ['/miembros/*'];

    /** @var array<string, list<string>> per process: routes only change with a deploy */
    private static array $browserPatterns = [];

    public function __construct(
        private readonly Router $router,
    ) {}

    /**
     * Marks the answer to a request as never measured: an Inertia page answered with an error
     * status (403, 404, 503…) from a middleware or a controller, or any page a module wants left
     * out. Call it before the page is rendered; the shared prop `analytics` is then null. A page
     * answered with a status of 400 or more is left out anyway (HandleInertiaRequests), so this is
     * for what must never be measured whatever its status.
     */
    public static function exclude(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, true);
    }

    public function excludes(Request $request): bool
    {
        if ($request->attributes->get(self::ATTRIBUTE) === true) {
            return true;
        }

        $route = $request->route();
        $name = $route instanceof Route ? $route->getName() : null;
        if (is_string($name) && $this->isExcludedName($name)) {
            return true;
        }

        return AnalyticsPathPattern::anyMatches($this->patterns(self::PATHS), '/'.ltrim($request->path(), '/'));
    }

    /**
     * Every excluded path as a pattern for the browser: the fixed list and the static part of the
     * address of every excluded route (`/restablecer-contrasena/{token}` → `/restablecer-contrasena/*`).
     *
     * @return list<string>
     */
    public function browserPatterns(): array
    {
        $routes = $this->router->getRoutes();
        $key = spl_object_id($routes).'|'.count($routes->getRoutes());

        return self::$browserPatterns[$key] ??= $this->collectBrowserPatterns();
    }

    /**
     * @return list<string>
     */
    private function collectBrowserPatterns(): array
    {
        $patterns = self::PATHS;

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            $name = $route->getName();
            if (! is_string($name) || ! $this->isExcludedName($name)) {
                continue;
            }

            $uri = '/'.ltrim($route->uri(), '/');
            $brace = strpos($uri, '{');
            if ($brace === false) {
                $patterns[] = $uri;

                continue;
            }

            $static = rtrim(substr($uri, 0, $brace), '/');
            // The static part ends inside a segment (`/a/b{x}`): the whole segment's parent is the prefix
            if (! str_ends_with(substr($uri, 0, $brace), '/')) {
                $static = substr($static, 0, (int) strrpos($static, '/'));
            }

            $patterns[] = $static.'/*';
        }

        return array_map(
            static fn (AnalyticsPathPattern $pattern): string => $pattern->toString(),
            $this->patterns($patterns),
        );
    }

    /**
     * @param  list<string>  $paths
     * @return list<AnalyticsPathPattern>
     */
    private function patterns(array $paths): array
    {
        $patterns = [];
        foreach ($paths as $path) {
            $pattern = AnalyticsPathPattern::tryFrom($path);
            // Never `/*`: a route at the root would exclude the whole site from the browser's list
            if ($pattern instanceof AnalyticsPathPattern && (! $pattern->isPrefix() || $pattern->toString() !== '/*')) {
                $patterns[$pattern->toString()] = $pattern;
            }
        }

        return array_values($patterns);
    }

    private function isExcludedName(string $name): bool
    {
        return array_any(self::ROUTE_NAMES, fn ($excluded) => str_ends_with($excluded, '*')
            ? str_starts_with($name, substr($excluded, 0, -1))
            : $name === $excluded);
    }
}
