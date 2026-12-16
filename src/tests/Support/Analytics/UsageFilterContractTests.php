<?php

declare(strict_types=1);

namespace Tests\Support\Analytics;

use App\Application\Analytics\Services\UsageFilterRegistryInterface;

/**
 * Checks for a module's usage filters (core#944). Use it in a test that boots the module (a
 * `ModuleTestCase` with `$autoEnableModule` on, or `UsageFilterTestCase`): the module's provider
 * has then declared its filters in the registry, as on a site.
 *
 *     $this->assertUsageFilters('GameTables/Index', [
 *         'system' => ['dnd5e', 'call-of-cthulhu'],   // a closed list
 *         'search' => null,                            // open: only «set» is ever sent
 *     ]);
 */
trait UsageFilterContractTests
{
    /**
     * What the page reports, exactly: the filters it declares and the values each may send (a
     * closed list in its declared order, `null` for an open filter), nothing more.
     *
     * @param  array<string, list<string>|null>  $expected
     */
    protected function assertUsageFilters(string $page, array $expected): void
    {
        $this->assertSame(
            $expected,
            app(UsageFilterRegistryInterface::class)->forPage($page),
            sprintf('The usage filters of "%s" are not the ones expected.', $page),
        );
    }

    /**
     * The page declares nothing, so no filter of it is ever sent.
     */
    protected function assertNoUsageFilters(string $page): void
    {
        $this->assertUsageFilters($page, []);
    }
}
