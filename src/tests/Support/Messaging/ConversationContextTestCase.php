<?php

declare(strict_types=1);

namespace Tests\Support\Messaging;

use LogicException;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Base for a module's conversation context test (core#905): set `$moduleName`, and say how to build
 * the context and a thing with participants. The module is discovered and enabled before each test,
 * so its provider registers the context as on a site. The checks are in
 * ConversationContextContractTests, which a test with another base class can use directly.
 * FakeConversationContext and FakeConversationParty are doubles for tests that only need one.
 */
abstract class ConversationContextTestCase extends ModuleTestCase
{
    use ConversationContextContractTests;

    protected bool $autoEnableModule = true;

    protected function conversationContextOwner(): string
    {
        return $this->moduleName ?? throw new LogicException('Set $moduleName to the module that registers the context.');
    }
}
