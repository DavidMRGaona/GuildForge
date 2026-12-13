<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Registries;

use App\Application\Messaging\Contracts\ConversationPartyInterface;
use App\Application\Messaging\Services\ConversationPartyRegistryInterface;

final class ConversationPartyRegistry extends TypedClassRegistry implements ConversationPartyRegistryInterface
{
    protected function contract(): string
    {
        return ConversationPartyInterface::class;
    }

    protected function kind(): string
    {
        return 'party';
    }

    protected function typeOf(object $instance): string
    {
        /** @var ConversationPartyInterface $instance */
        return $instance->type();
    }
}
