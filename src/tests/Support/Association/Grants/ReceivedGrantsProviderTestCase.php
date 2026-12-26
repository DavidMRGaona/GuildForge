<?php

declare(strict_types=1);

namespace Tests\Support\Association\Grants;

use LogicException;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Base for a module's test of its provider of received grants (core#1026): set `$moduleName`, and
 * say how to build the provider and its grants. The module is discovered and enabled before each
 * test, so it registers the provider as on a site. The checks are in
 * ReceivedGrantsProviderContractTests, which a test with another base class can use directly.
 */
abstract class ReceivedGrantsProviderTestCase extends ModuleTestCase
{
    use ReceivedGrantsProviderContractTests;

    protected bool $autoEnableModule = true;

    protected function receivedGrantsProviderOwner(): string
    {
        return $this->moduleName ?? throw new LogicException('Set $moduleName to the module that registers the provider.');
    }
}
