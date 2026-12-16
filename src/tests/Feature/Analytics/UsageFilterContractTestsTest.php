<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Application\Analytics\DTOs\UsageFilterDTO;
use App\Application\Analytics\Services\UsageFilterRegistryInterface;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Support\Analytics\UsageFilterContractTests;
use Tests\TestCase;

/**
 * The helper modules test their filters with (core#944).
 */
final class UsageFilterContractTestsTest extends TestCase
{
    use UsageFilterContractTests;

    public function test_it_compares_what_a_page_declares(): void
    {
        app(UsageFilterRegistryInterface::class)->registerMany([
            UsageFilterDTO::closed('system', 'Example/Index', ['dnd5e', 'coc']),
            UsageFilterDTO::open('search', 'Example/Index'),
        ], 'example', ['Example']);

        $this->assertUsageFilters('Example/Index', ['system' => ['dnd5e', 'coc'], 'search' => null]);
        $this->assertNoUsageFilters('Example/Other');
    }

    public function test_it_fails_when_the_page_declares_something_else(): void
    {
        app(UsageFilterRegistryInterface::class)->registerMany([UsageFilterDTO::open('search', 'Example/Index')], 'example', ['Example']);

        $this->expectException(AssertionFailedError::class);

        $this->assertUsageFilters('Example/Index', ['search' => ['x']]);
    }
}
