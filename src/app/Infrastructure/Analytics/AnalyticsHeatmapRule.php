<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics;

use App\Domain\Analytics\ValueObjects\AnalyticsPathPattern;
use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use ReflectionNamedType;
use Throwable;

/**
 * Which pages may carry a heatmap (core#942). Umami's recorder reads neither `data-before-send` nor
 * «do not track» and keeps the whole address of what it sees, so none of the browser's cleaning
 * reaches it: a heatmap page must be one whose address names nobody and nothing secret. Refused:
 * a pattern that meets a page never measured or one measured as a group (public profiles), a
 * segment that looks like an id or a token, and a prefix that covers pages addressed by an id or a
 * token (`/correos/*`, a resource bound by its primary key).
 */
final class AnalyticsHeatmapRule
{
    public const string EXCLUDED = 'excluded';

    public const string GROUPED = 'grouped';

    public const string IDENTIFIER = 'identifier';

    /** Route parameters that hold an id or a token by their name */
    private const array IDENTIFYING_NAMES = ['id', 'uuid', 'token', 'hash', 'signature', 'user', 'account', 'key', 'code', 'secret', 'record'];

    /** Values a constraint of an identifying parameter accepts */
    private const array IDENTIFIER_SAMPLES = ['0190a8d2-7c1e-7cc4-9f3e-0123456789ab', '12345', '0123456789abcdef0123456789abcdef'];

    /** @var array<string, string|null> per process: routes only change with a deploy */
    private static array $refusals = [];

    public function __construct(
        private readonly Router $router,
        private readonly AnalyticsExclusions $exclusions,
    ) {}

    /**
     * Why a pattern may not carry a heatmap, or null when it may.
     */
    public function refusal(AnalyticsPathPattern $pattern): ?string
    {
        $routes = $this->router->getRoutes();
        $key = spl_object_id($routes).'|'.count($routes->getRoutes()).'|'.$pattern->toString();

        if (! array_key_exists($key, self::$refusals)) {
            self::$refusals[$key] = $this->decide($pattern);
        }

        return self::$refusals[$key];
    }

    private function decide(AnalyticsPathPattern $pattern): ?string
    {
        foreach (AnalyticsPathPattern::listFrom(AnalyticsExclusions::GROUPED_PATHS) as $grouped) {
            if ($pattern->overlaps($grouped)) {
                return self::GROUPED;
            }
        }

        $excluded = [...AnalyticsExclusions::PATHS, ...$this->exclusions->browserPatterns()];
        foreach (array_unique($excluded) as $path) {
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

        if ($pattern->isPrefix() && $this->coversIdentifyingRoute($pattern)) {
            return self::IDENTIFIER;
        }

        return null;
    }

    /**
     * Whether a page below the prefix is addressed by an id or a token.
     */
    private function coversIdentifyingRoute(AnalyticsPathPattern $pattern): bool
    {
        $base = $this->segments($pattern->path());

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }

            $segments = $this->segments('/'.ltrim($route->uri(), '/'));
            if (count($segments) <= count($base) || ! $this->startsWith($segments, $base)) {
                continue;
            }

            foreach (array_slice($segments, count($base)) as $segment) {
                if (preg_match('/\{(\w+)\??\}/', $segment, $match) === 1 && $this->identifies($route, $match[1])) {
                    return true;
                }
            }
        }

        return false;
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

    private function identifies(Route $route, string $parameter): bool
    {
        $name = strtolower($parameter);
        if (in_array($name, self::IDENTIFYING_NAMES, true) || preg_match('/(_id|id|token|hash|uuid)$/', $name) === 1) {
            return true;
        }

        $constraint = $route->wheres[$parameter] ?? null;
        if (is_string($constraint)) {
            foreach (self::IDENTIFIER_SAMPLES as $sample) {
                if (@preg_match('#^(?:'.$constraint.')$#D', $sample) === 1) {
                    return true;
                }
            }
        }

        $field = $route->bindingFieldFor($parameter);
        if (is_string($field)) {
            return in_array(strtolower($field), ['id', 'uuid'], true);
        }

        return $this->boundByPrimaryKey($route, $parameter);
    }

    /**
     * A parameter bound to a model that is found by its primary key (implicit binding).
     */
    private function boundByPrimaryKey(Route $route, string $parameter): bool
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

                return $model->getRouteKeyName() === $model->getKeyName();
            }
        } catch (Throwable) {
            // A controller that cannot be read: the name and the constraint decided already
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function segments(string $path): array
    {
        return array_values(array_filter(explode('/', $path), static fn (string $segment): bool => $segment !== ''));
    }
}
