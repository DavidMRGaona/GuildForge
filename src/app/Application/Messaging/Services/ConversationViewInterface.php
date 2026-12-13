<?php

declare(strict_types=1);

namespace App\Application\Messaging\Services;

use App\Application\Messaging\DTOs\ConversationHandleDTO;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The conversation about a module's thing, ready to embed in the module's page (core#905).
 */
interface ConversationViewInterface
{
    /**
     * The handle for the viewer; null when they do not take part (nor could), while somebody
     * impersonates, for a type nobody offers now, or on any failure.
     */
    public function forContext(string $type, string $contextId, Authenticatable $viewer): ?ConversationHandleDTO;
}
