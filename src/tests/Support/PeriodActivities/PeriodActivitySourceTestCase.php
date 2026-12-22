<?php

declare(strict_types=1);

namespace Tests\Support\PeriodActivities;

use LogicException;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Base for a module's period activity source test (core#1021): set `$moduleName`, and say how to
 * build the source, an activity that counts and one that does not. The module is discovered and
 * enabled before each test, so its provider registers the source as on a site. The checks are in
 * PeriodActivitySourceContractTests, which a test with another base class can use directly
 * (booting the module itself).
 */
abstract class PeriodActivitySourceTestCase extends ModuleTestCase
{
    use PeriodActivitySourceContractTests;

    protected bool $autoEnableModule = true;

    protected function periodActivitySourceOwner(): string
    {
        return $this->moduleName ?? throw new LogicException('Set $moduleName to the module that registers the source.');
    }
}
