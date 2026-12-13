<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Registries;

use App\Application\Messaging\Contracts\ConversationContextInterface;
use App\Application\Messaging\Services\ConversationContextRegistryInterface;

final class ConversationContextRegistry extends TypedClassRegistry implements ConversationContextRegistryInterface
{
    protected function contract(): string
    {
        return ConversationContextInterface::class;
    }

    protected function kind(): string
    {
        return 'context';
    }

    protected function typeOf(object $instance): string
    {
        /** @var ConversationContextInterface $instance */
        return $instance->type();
    }
}
