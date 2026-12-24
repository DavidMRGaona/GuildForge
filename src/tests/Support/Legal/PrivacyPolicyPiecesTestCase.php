<?php

declare(strict_types=1);

namespace Tests\Support\Legal;

use LogicException;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Base for a module's privacy policy pieces test (core#1278): set `$moduleName`. The module is discovered
 * and enabled before each test, so its provider registers its pieces as on a site. The checks are in
 * PrivacyPolicyPiecesContractTests, which a test with another base class can use directly.
 *
 *     final class PrivacyPolicyPiecesTest extends PrivacyPolicyPiecesTestCase
 *     {
 *         protected ?string $moduleName = 'game-tables';
 *     }
 */
abstract class PrivacyPolicyPiecesTestCase extends ModuleTestCase
{
    use PrivacyPolicyPiecesContractTests;

    protected bool $autoEnableModule = true;

    protected function privacyPolicyPiecesOwner(): string
    {
        return $this->moduleName ?? throw new LogicException('Set $moduleName to the module that registers the pieces.');
    }
}
