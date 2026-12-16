<?php

declare(strict_types=1);

namespace App\Application\Analytics\Services;

use App\Application\Analytics\DTOs\UsageFilterDTO;

/**
 * The filters pages declare for usage analytics (core#944). Modules return theirs from
 * `ModuleServiceProvider::registerUsageFilters()`; the core's are registered by the container.
 */
interface UsageFilterRegistryInterface
{
    /**
     * The core registers its own with no prefixes (any page). A module is held to its page
     * prefixes: a filter on a page whose component's first segment is not one of them is left out.
     *
     * @param  list<UsageFilterDTO>  $filters
     * @param  list<string>|null  $pagePrefixes  the module's page prefixes; null only for the core
     */
    public function registerMany(array $filters, string $module = 'core', ?array $pagePrefixes = null): void;

    /**
     * What a page may report, by filter key: the values it allows, or `null` for an open filter.
     * A filter whose values cannot be read is left out (nothing is sent for it), as is a key two
     * owners declared for the same page. Never throws.
     *
     * @return array<string, list<string>|null>
     */
    public function forPage(string $component): array;
}
