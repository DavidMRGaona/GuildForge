<?php

declare(strict_types=1);

namespace Tests\Support\AnnouncedContent;

use LogicException;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Base for a module's announced content source test (core#1169): set `$moduleName`, and say how to
 * build the source, something that can be announced and how to withdraw it. The module is discovered
 * and enabled before each test, so its provider registers the source as on a site. The checks are in
 * AnnouncedContentSourceContractTests, which a test with another base class can use directly
 * (booting the module itself).
 */
abstract class AnnouncedContentSourceTestCase extends ModuleTestCase
{
    use AnnouncedContentSourceContractTests;

    protected bool $autoEnableModule = true;

    protected function announcedContentSourceOwner(): string
    {
        return $this->moduleName ?? throw new LogicException('Set $moduleName to the module that registers the source.');
    }
}
