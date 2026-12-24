<?php

declare(strict_types=1);

namespace Tests\Support\Authorization;

use LogicException;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Base for a module's association member history provider test (core#1022): set `$moduleName`, and
 * say how to build the provider and its members. The module is discovered and enabled before each
 * test, so its provider registers the history as on a site. The checks are in
 * AssociationMemberHistoryProviderContractTests, which a test with another base class can use directly.
 */
abstract class AssociationMemberHistoryProviderTestCase extends ModuleTestCase
{
    use AssociationMemberHistoryProviderContractTests;

    protected bool $autoEnableModule = true;

    protected function associationMemberHistoryProviderOwner(): string
    {
        return $this->moduleName ?? throw new LogicException('Set $moduleName to the module that registers the provider.');
    }
}
