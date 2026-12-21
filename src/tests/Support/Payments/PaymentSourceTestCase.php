<?php

declare(strict_types=1);

namespace Tests\Support\Payments;

use LogicException;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Base for a module's payment source test (core#1024): set `$moduleName`, and say how to build the
 * source, a payment, its payer's data and somebody who may see it. The module is discovered and enabled
 * before each test, so its provider registers the source as on a site. The checks are in
 * PaymentSourceContractTests, which a test with another base class can use directly (booting the module
 * itself).
 */
abstract class PaymentSourceTestCase extends ModuleTestCase
{
    use PaymentSourceContractTests;

    protected bool $autoEnableModule = true;

    protected function paymentSourceOwner(): string
    {
        return $this->moduleName ?? throw new LogicException('Set $moduleName to the module that registers the source.');
    }
}
