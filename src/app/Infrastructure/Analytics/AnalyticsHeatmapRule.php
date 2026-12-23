<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics;

use App\Application\Analytics\Services\PublicMiddlewareRegistryInterface;
use App\Domain\Analytics\ValueObjects\AnalyticsPathPattern;
use App\Http\Middleware\AllowCameraOnThisPage;
use App\Http\Middleware\ApplyImpersonation;
use App\Http\Middleware\BlockBotsMiddleware;
use App\Http\Middleware\BlockSiteWritesWhenImpersonatingReadOnly;
use App\Http\Middleware\EnsureEmailIsVerifiedWhenRequired;
use App\Http\Middleware\EnsureLoginIsEnabled;
use App\Http\Middleware\EnsurePublicNameIsChosen;
use App\Http\Middleware\EnsureRegistrationIsEnabled;
use App\Http\Middleware\EnsureSessionPassedTwoFactor;
use App\Http\Middleware\EnsureSiteIsNotInMaintenance;
use App\Http\Middleware\EnsureWebPushIsEnabled;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepOutOfSearchEngines;
use App\Http\Middleware\RecordAccountUse;
use App\Http\Middleware\SecurityHeadersMiddleware;
use App\Http\Middleware\ThrottleWhereListed;
use Filament\Notifications\Http\Middleware\InitializeNotificationMailbox;
use Illuminate\Auth\Middleware\RedirectIfAuthenticated;
use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use ReflectionNamedType;
use Throwable;

/**
 * Which pages may carry a heatmap (core#942). Umami's recorder reads neither `data-before-send` nor
 * «do not track» and keeps the whole address of what it sees, so none of the browser's cleaning
 * reaches it: a heatmap page must be a public one whose address names nobody and nothing secret.
 *
 * It fails closed. Refused: a pattern that meets a page never measured or one measured as a group
 * (public profiles); a segment that looks like an id or a token (numbers too); and any pattern that
 * covers a page behind a middleware that may refuse guests (`auth`, a gate, `verified`… or any middleware
 * the rule does not know, unless an enabled module declares it its own and public, core#998) or, for a prefix, a page whose address carries a parameter not known
 * to be words: only a name of ALLOWED_NAMES, a `where` constraint that refuses ids and tokens, or a
 * binding to a model by a key named in ALLOWED_NAMES say so.
 *
 * Decisions are kept in the cache under the route table (AnalyticsExclusions::routesFingerprint()),
 * so the routes are walked once per pattern and deploy, never on every page.
 */
final class AnalyticsHeatmapRule
{
    public const string EXCLUDED = 'excluded';

    public const string GROUPED = 'grouped';

    public const string IDENTIFIER = 'identifier';

    public const string PRIVATE = 'private';

    /** Parameter names that hold words, never an id or a token */
    public const array ALLOWED_NAMES = ['slug', 'category', 'tag', 'section', 'year', 'month', 'day', 'locale'];

    /**
     * Middleware that never refuses a guest: the web stack, throttling and the core's own switches.
     * Everything else (`auth`, `can`, `verified`, `signed`, a module's own) makes a page private.
     */
    private const array PUBLIC_MIDDLEWARE = [
        AllowCameraOnThisPage::class,
        ApplyImpersonation::class,
        BlockBotsMiddleware::class,
        BlockSiteWritesWhenImpersonatingReadOnly::class,
        EnsureLoginIsEnabled::class,
        EnsurePublicNameIsChosen::class,
        EnsureRegistrationIsEnabled::class,
        EnsureSessionPassedTwoFactor::class,
        EnsureSiteIsNotInMaintenance::class,
        EnsureWebPushIsEnabled::class,
        HandleInertiaRequests::class,
        KeepOutOfSearchEngines::class,
        RecordAccountUse::class,
        SecurityHeadersMiddleware::class,
        ThrottleWhereListed::class,
        AddQueuedCookiesToResponse::class,
        EncryptCookies::class,
        PreventRequestForgery::class,
        SubstituteBindings::class,
        ThrottleRequests::class,
        StartSession::class,
        ShareErrorsFromSession::class,
        RedirectIfAuthenticated::class,
        InitializeNotificationMailbox::class,
    ];

    /** Aliases that stand for the middleware above (a group's own name is expanded before) */
    private const array PUBLIC_ALIASES = ['web', 'throttle', 'guest'];

    /** Values that must not fit a parameter's constraint for it to count as words */
    private const array IDENTIFIER_SAMPLES = [
        '0190a8d2-7c1e-7cc4-9f3e-0123456789ab',
        '12345',
        '0123456789abcdef0123456789abcdef',
        'Ab3dEf-hIjKlMnOpQrStUvWxYz012345678_abcdefg',
    ];

    /** @var array<string, string> per process too (one request under PHP-FPM); '' means allowed */
    private static array $decisions = [];

    public function __construct(
        private readonly Router $router,
        private readonly AnalyticsExclusions $exclusions,
        private readonly PublicMiddlewareRegistryInterface $publicMiddleware,
    ) {}

    /**
     * Why a pattern may not carry a heatmap, or null when it may.
     */
    public function refusal(AnalyticsPathPattern $pattern): ?string
    {
        $key = $this->cacheKey($pattern);
        $local = spl_object_id($this->router->getRoutes()).'|'.$key;
        $decision = self::$decisions[$local] ??= $this->exclusions->remembered($key, fn (): string => $this->decide($pattern) ?? '');

        return $decision === '' ? null : $decision;
    }

    /**
     * Where the decision about a pattern is kept: it changes with the route table.
     */
    public function cacheKey(AnalyticsPathPattern $pattern): string
    {
        return $this->exclusions->cacheKey('analytics:heatmap:', '|'.$pattern->toString());
    }

    private function decide(AnalyticsPathPattern $pattern): ?string
    {
        foreach (AnalyticsPathPattern::listFrom(AnalyticsExclusions::GROUPED_PATHS) as $grouped) {
            if ($pattern->overlaps($grouped)) {
                return self::GROUPED;
            }
        }

        foreach (array_unique([...AnalyticsExclusions::PATHS, ...$this->exclusions->browserPatterns()]) as $path) {
            $other = AnalyticsPathPattern::tryFrom($path);
            if ($other instanceof AnalyticsPathPattern && $pattern->overlaps($other)) {
                return self::EXCLUDED;
            }
        }

        foreach ($this->segments($pattern->path()) as $segment) {
            if (AnalyticsPathPattern::looksLikeIdentifier($segment)) {
                return self::IDENTIFIER;
            }
        }

        return $this->coveredRoutesRefusal($pattern);
    }

    /**
     * The pages the pattern covers: none may be behind `auth` and, for a prefix, none may be
     * addressed by something that could be an id or a token.
     */
    private function coveredRoutesRefusal(AnalyticsPathPattern $pattern): ?string
    {
        $base = $this->segments($pattern->path());
        $identifier = false;

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }

            $segments = $this->segments('/'.ltrim($route->uri(), '/'));
            $covered = $pattern->isPrefix()
                ? count($segments) > count($base) && $this->startsWith($segments, $base)
                : count($segments) === count($base) && $this->startsWith($segments, $base);

            if (! $covered) {
                continue;
            }

            if ($this->isPrivate($route)) {
                return self::PRIVATE;
            }

            if ($pattern->isPrefix() && ! $identifier) {
                foreach (array_slice($segments, count($base)) as $segment) {
                    if (preg_match('/\{(\w+)\??\}/', $segment, $match) === 1 && ! $this->holdsWords($route, $match[1])) {
                        $identifier = true;
                    }
                }
            }
        }

        return $identifier ? self::IDENTIFIER : null;
    }

    /**
     * @param  list<string>  $segments  of a route, `{param}` standing for any value
     * @param  list<string>  $base
     */
    private function startsWith(array $segments, array $base): bool
    {
        foreach ($base as $index => $segment) {
            $routeSegment = $segments[$index] ?? '';
            if ($routeSegment !== $segment && preg_match('/^\{\w+\??\}$/', $routeSegment) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * A page that may refuse guests (or that only whoever holds a secret link reaches): any of its
     * middleware, groups and aliases expanded, that is `auth` or a subclass, a gate (`can:`), a guard,
     * `verified`, the site's own verification, a signed link, or anything the rule does not know.
     * It fails closed: only the middleware of PUBLIC_MIDDLEWARE (the web stack, throttling, the
     * core's own switches) leave a page public; a closure, an alias nobody answers for, a class not
     * listed and any failure reading the route count as private.
     */
    private function isPrivate(Route $route): bool
    {
        try {
            // What the route itself names: the site's verification is inert for guests inside the web
            // group, but a route that asks for it by name is a page for signed-in people. Only that
            // is read here: the rest comes expanded below, with `withoutMiddleware()` applied
            $excluded = $route->excludedMiddleware();
            foreach ($route->gatherMiddleware() as $middleware) {
                if (! is_string($middleware)) {
                    return true;
                }

                $name = explode(':', $middleware, 2)[0];
                $class = $this->router->getMiddleware()[$name] ?? $name;
                if ($class === EnsureEmailIsVerifiedWhenRequired::class && ! in_array($name, $excluded, true) && ! in_array($class, $excluded, true)) {
                    return true;
                }
            }

            foreach ($this->router->gatherRouteMiddleware($route) as $middleware) {
                if (! is_string($middleware) || $this->refusesGuests($middleware)) {
                    return true;
                }
            }
        } catch (Throwable) {
            return true;
        }

        return false;
    }

    private function refusesGuests(string $middleware): bool
    {
        $name = explode(':', $middleware, 2)[0];
        $class = $this->router->getMiddleware()[$name] ?? $name;
        $class = is_string($class) ? explode(':', $class, 2)[0] : $name;

        // Inside the web group it is inert for guests (a route that names it is read in isPrivate())
        if ($class === EnsureEmailIsVerifiedWhenRequired::class) {
            return false;
        }

        // These refuse guests; anything else not listed is unknown, so treated alike
        return ! in_array($name, self::PUBLIC_ALIASES, true)
            && ! in_array($class, self::PUBLIC_MIDDLEWARE, true)
            && ! in_array(ltrim($class, '\\'), $this->publicMiddleware->classes(), true);
    }

    /**
     * Whether a parameter is known to hold words. How it is bound decides first: a binding field or
     * a model found by its key holds words only when that key is named like words (`{tag:slug}`,
     * never `{category:id}` nor a model found by a UUID primary key), whatever the parameter is
     * called. Unbound, a constraint that refuses ids and tokens or a name of ALLOWED_NAMES say so.
     * Anything else, a failure included, may be an id.
     */
    private function holdsWords(Route $route, string $parameter): bool
    {
        $field = $route->bindingFieldFor($parameter);
        if (is_string($field)) {
            return in_array(strtolower($field), self::ALLOWED_NAMES, true);
        }

        $bound = $this->modelKeyHoldsWords($route, $parameter);
        if ($bound !== null) {
            return $bound;
        }

        $constraint = $route->wheres[$parameter] ?? null;
        if (is_string($constraint)) {
            foreach (self::IDENTIFIER_SAMPLES as $sample) {
                $fits = @preg_match('#^(?:'.$constraint.')$#D', $sample);
                if ($fits !== 0) {
                    return false;
                }
            }

            return true;
        }

        return in_array(strtolower($parameter), self::ALLOWED_NAMES, true);
    }

    /**
     * For a parameter bound to a model: whether the key it is found by is named like words (a slug,
     * not its primary key, a handle or an email). Null when it is not bound to a model; false when
     * that cannot be read.
     */
    private function modelKeyHoldsWords(Route $route, string $parameter): ?bool
    {
        try {
            foreach ($route->signatureParameters(['subClass' => UrlRoutable::class]) as $signature) {
                $type = $signature->getType();
                if ($signature->getName() !== $parameter || ! $type instanceof ReflectionNamedType) {
                    continue;
                }

                $class = $type->getName();
                if (! is_subclass_of($class, Model::class)) {
                    return false;
                }

                $model = new $class;

                return in_array(strtolower($model->getRouteKeyName()), self::ALLOWED_NAMES, true);
            }
        } catch (Throwable) {
            // A controller or a model that cannot be read: it may be an id
            return false;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function segments(string $path): array
    {
        return array_values(array_filter(explode('/', $path), static fn (string $segment): bool => $segment !== ''));
    }
}
