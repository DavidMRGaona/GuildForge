<?php

declare(strict_types=1);

namespace Tests\Support\Association\Fees;

use LogicException;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Base for a module's fee schedule provider test (core#1018): set `$moduleName`, and say how to
 * build the provider and its fees. The module is discovered and enabled before each test, so its
 * provider registers the fee schedule as on a site. The checks are in
 * FeeScheduleProviderContractTests, which a test with another base class can use directly.
 */
abstract class FeeScheduleProviderTestCase extends ModuleTestCase
{
    use FeeScheduleProviderContractTests;

    protected bool $autoEnableModule = true;

    protected function feeScheduleProviderOwner(): string
    {
        return $this->moduleName ?? throw new LogicException('Set $moduleName to the module that registers the provider.');
    }
}
