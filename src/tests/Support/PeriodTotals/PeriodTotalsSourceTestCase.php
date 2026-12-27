<?php

declare(strict_types=1);

namespace Tests\Support\PeriodTotals;

use LogicException;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Base for a module's period totals source test (core#1333): set `$moduleName`, and say how to
 * build the source, something it counts and something it does not. The module is discovered and
 * enabled before each test, so its provider registers the source as on a site. The checks are in
 * PeriodTotalsSourceContractTests, which a test with another base class can use directly (booting
 * the module itself).
 */
abstract class PeriodTotalsSourceTestCase extends ModuleTestCase
{
    use PeriodTotalsSourceContractTests;

    protected bool $autoEnableModule = true;

    protected function periodTotalsSourceOwner(): string
    {
        return $this->moduleName ?? throw new LogicException('Set $moduleName to the module that registers the source.');
    }
}
