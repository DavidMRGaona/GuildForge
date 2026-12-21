<?php

declare(strict_types=1);

namespace Tests\Support\PersonalData;

use LogicException;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Base for a module's personal data source test (core#1055): set `$moduleName`, and say how to build
 * the source, store a person's data and which tables it keeps. The module is discovered and enabled
 * before each test, so its provider registers the source as on a site. The checks are in
 * PersonalDataSourceContractTests, which a test with another base class can use directly.
 */
abstract class PersonalDataSourceTestCase extends ModuleTestCase
{
    use PersonalDataSourceContractTests;

    protected bool $autoEnableModule = true;

    protected function personalDataSourceOwner(): string
    {
        return $this->moduleName ?? throw new LogicException('Set $moduleName to the module that registers the source.');
    }
}
