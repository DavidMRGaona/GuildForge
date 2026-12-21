<?php

declare(strict_types=1);

namespace Tests\Support\Authorization;

use LogicException;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Base for a module's association member count provider test (core#1017): set `$moduleName`, and
 * say how to build the provider and its members. The module is discovered and enabled before each
 * test, so its provider registers the count as on a site. The checks are in
 * AssociationMemberCountProviderContractTests, which a test with another base class can use directly.
 */
abstract class AssociationMemberCountProviderTestCase extends ModuleTestCase
{
    use AssociationMemberCountProviderContractTests;

    protected bool $autoEnableModule = true;

    protected function associationMemberCountProviderOwner(): string
    {
        return $this->moduleName ?? throw new LogicException('Set $moduleName to the module that registers the provider.');
    }
}
