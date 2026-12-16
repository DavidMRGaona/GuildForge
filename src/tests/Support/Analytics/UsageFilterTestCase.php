<?php

declare(strict_types=1);

namespace Tests\Support\Analytics;

use Tests\Support\Modules\ModuleTestCase;

/**
 * Base for a module's usage filter test (core#944): set `$moduleName`; the module is discovered and
 * enabled before each test, so its provider declares its filters as on a site. The checks are in
 * UsageFilterContractTests, which a test with another base class can use directly.
 */
abstract class UsageFilterTestCase extends ModuleTestCase
{
    use UsageFilterContractTests;

    protected bool $autoEnableModule = true;
}
