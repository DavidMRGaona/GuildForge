<?php

declare(strict_types=1);

namespace Tests\Support\Filament;

use Filament\Resources\Resource as FilamentResource;
use ReflectionProperty;

/**
 * Every panel resource says how the panel's search finds it (core#978): the attributes it is
 * searched by (`$recordTitleAttribute` or `getGloballySearchableAttributes()`), or
 * `$isGloballySearchable = false` when it is left out on purpose. A resource that says neither
 * is silently missing from the search. Modules call it with their own namespace, e.g.
 * `$this->assertPanelResourcesDeclareGlobalSearch('Modules\\Inventory\\')`.
 */
trait AssertsGlobalSearchConvention
{
    protected function assertPanelResourcesDeclareGlobalSearch(string $namespace): void
    {
        $resources = array_values(array_filter(
            AdminPanel::get()->getResources(),
            static fn (string $resource): bool => str_starts_with($resource, $namespace),
        ));

        $this->assertNotSame([], $resources, "No panel resource is registered under {$namespace}");

        $undeclared = array_values(array_filter(
            $resources,
            self::isSearchedByNothing(...),
        ));

        $this->assertSame(
            [],
            $undeclared,
            'These resources neither declare what the panel search finds them by nor set $isGloballySearchable = false',
        );
    }

    /**
     * @param  class-string  $resource
     */
    private static function isSearchedByNothing(string $resource): bool
    {
        if (! is_a($resource, FilamentResource::class, true)) {
            return false;
        }

        $searchable = (new ReflectionProperty($resource, 'isGloballySearchable'))->getValue();

        return $searchable === true && $resource::getGloballySearchableAttributes() === [];
    }
}
