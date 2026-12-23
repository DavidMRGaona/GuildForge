<?php

declare(strict_types=1);

namespace Tests\Support\Mail;

use LogicException;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Base for the test of a module's source of titles (core#1229): set `$moduleName`, and say how to
 * build the source and the things it names. The module is discovered and enabled before each test, so
 * its provider registers the source as on a site. The checks are in
 * MailSubjectTitleSourceContractTests, which a test with another base class can use directly
 * (booting the module itself).
 */
abstract class MailSubjectTitleSourceTestCase extends ModuleTestCase
{
    use MailSubjectTitleSourceContractTests;

    protected bool $autoEnableModule = true;

    protected function mailSubjectTitleSourceOwner(): string
    {
        return $this->moduleName ?? throw new LogicException('Set $moduleName to the module that registers the source.');
    }
}
