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
     * @param  list<UsageFilterDTO>  $filters
     */
    public function registerMany(array $filters, string $module = 'core'): void;

    /**
     * What a page may report, by filter key: the values it allows, or `null` for an open filter.
     * A filter whose values cannot be read is left out (nothing is sent for it), as is a key two
     * owners declared for the same page. Never throws.
     *
     * @return array<string, list<string>|null>
     */
    public function forPage(string $component): array;
}
