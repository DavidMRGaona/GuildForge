<?php

declare(strict_types=1);

namespace App\Application\Analytics\Services;

/**
 * The middleware that modules declare as never refusing a guest (core#998), so a page behind them
 * can carry a heatmap. Modules return theirs from `ModuleServiceProvider::publicMiddleware()`; the
 * loader hands them over only for enabled, compatible modules.
 */
interface PublicMiddlewareRegistryInterface
{
    /**
     * @param  list<mixed>  $classes  what the module declared; anything that is not an existing class
     *                                inside $namespace is left out, warned once a day
     * @param  string  $namespace  the module's namespace: only classes inside it count
     */
    public function registerMany(array $classes, string $module, string $namespace): void;

    /**
     * The module's declarations could not be read: they count as nothing declared.
     *
     * @param  class-string  $exception  only its class is logged, never its message
     */
    public function unreadable(string $module, string $exception): void;

    /**
     * The classes that stand, sorted and without repeats. Never throws.
     *
     * @return list<class-string>
     */
    public function classes(): array;
}
