<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics;

use App\Application\Analytics\Services\PublicMiddlewareRegistryInterface;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Domain\Analytics\ValueObjects\AnalyticsPathPattern;
use App\Domain\Modules\Entities\Module;
use App\Infrastructure\Support\DailyWarnings;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Throwable;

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

    /** How long the browser's list is kept: routes only change with a deploy or a module */
    private const int CACHE_SECONDS = 86_400;

    /**
     * Raise it whenever what decides changes (these lists, AnalyticsHeatmapRule): decisions kept
     * under an older one are never read again.
     */
    public const int RULES_VERSION = 3;

    /** Keeps the warnings of the route decisions apart from other features' in the cache */
    public const string WARNING_PREFIX = 'analytics:warned:';

    /** @var array<string, list<string>> per process too (one request under PHP-FPM) */
    private static array $browserPatterns = [];

    private ?DailyWarnings $warnings = null;

    public function __construct(
        private readonly Router $router,
        private readonly EnabledModulesResolverInterface $modules,
        private readonly RouteFilesFingerprint $routeFiles,
        private readonly PublicMiddlewareRegistryInterface $publicMiddleware,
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
        $key = $this->cacheKey('analytics:excluded:');
        $local = spl_object_id($this->router->getRoutes()).'|'.$key;

        return self::$browserPatterns[$local] ??= $this->remembered($key, fn (): array => $this->collectBrowserPatterns());
    }

    /**
     * What tells one route table from another without walking it, the same in every process of a
     * deploy: the version of these rules, the core's version and deployed commit, the enabled
     * modules with their versions, a hash of the contents of the files that define routes and of
     * `bootstrap/app.php` (RouteFilesFingerprint: another key whenever one of them changes, whether
     * or not a commit is known; routes defined by a provider or a package follow the version, the
     * commit, the modules and the number of routes), and the compiled routes file when routes are
     * cached (building a compiled collection's routes rebuilds every one of them) or the number of
     * routes otherwise (cheap on a live collection). Anything unreadable makes it carry UNREADABLE:
     * cacheKey() and remembered() then never keep what was decided from it.
     */
    public function routesFingerprint(): string
    {
        $parts = [
            'rules:'.self::RULES_VERSION,
            'core:'.trim((string) @file_get_contents(base_path('VERSION'))),
            'commit:'.config('updates.core.commit'),
            'modules:'.$this->modulesFingerprint(),
            // What modules declare public decides pages too, with no version bump on a local copy
            'public-middleware:'.sha1(implode(',', $this->publicMiddleware->classes())),
            // A changed routes file changes the key, with no commit known too
            'files:'.$this->routeFiles->value(),
        ];

        $application = app();
        if ($application->routesAreCached()) {
            $path = $application->getCachedRoutesPath();
            $parts[] = 'cached:'.$path.':'.@filemtime($path);
        } else {
            $parts[] = 'live:'.count($this->router->getRoutes()->getRoutes());
        }

        return implode('|', $parts);
    }

    /**
     * The key of something decided from the route table, under $prefix. When any part of the
     * fingerprint could not be read (UNREADABLE) the key says so and remembered() never keeps it:
     * a constant key, so no rows pile up, and nothing worked out from unreadable parts is reused.
     */
    public function cacheKey(string $prefix, string $extra = ''): string
    {
        $fingerprint = $this->routesFingerprint();
        if (! str_contains($fingerprint, RouteFilesFingerprint::UNREADABLE)) {
            return $prefix.sha1($fingerprint.$extra);
        }

        // Every request now walks all the routes: say so once a day, with the reason and nothing else
        $this->warnings ??= new DailyWarnings(self::WARNING_PREFIX, static fn () => Cache::store());
        $this->warnings->warn(
            'route_fingerprint_unreadable',
            'Analytics cannot read the files that define routes or the enabled modules: its route decisions are worked out on every request until they can be read.',
            ['reason' => 'route_fingerprint_unreadable'],
        );

        return $prefix.RouteFilesFingerprint::UNREADABLE;
    }

    private function modulesFingerprint(): string
    {
        try {
            $modules = array_map(
                static fn (Module $module): string => $module->name()->value.'@'.$module->version()->value(),
                $this->modules->modules(),
            );
            sort($modules);

            return implode(',', $modules);
        } catch (Throwable) {
            return RouteFilesFingerprint::UNREADABLE;
        }
    }

    /**
     * A value kept in the cache for a day under a key of the route table; worked out again when the
     * cache cannot be used.
     *
     * @template T
     *
     * @param  Closure(): T  $compute
     * @return T
     */
    public function remembered(string $key, Closure $compute): mixed
    {
        // Worked out from something unreadable: never kept, never read
        if (str_contains($key, RouteFilesFingerprint::UNREADABLE)) {
            return $compute();
        }

        try {
            return Cache::remember($key, self::CACHE_SECONDS, $compute);
        } catch (Throwable) {
            return $compute();
        }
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
