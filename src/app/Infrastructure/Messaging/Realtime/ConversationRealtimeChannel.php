<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Realtime;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Messaging\Services\ConversationAccessInterface;
use App\Application\Realtime\Contracts\RealtimeChannelInterface;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;

/**
 * One conversation's channel (core#907): the numbers of entries written or changed, after which the
 * page asks for them through its usual request. Whoever may read the conversation listens, by the
 * page's own rule; nobody while impersonating. The registry keeps one instance for good, so the
 * services it asks are resolved on each check, never kept from another request.
 */
final readonly class ConversationRealtimeChannel implements RealtimeChannelInterface
{
    public const string NAME = 'core.conversations.{conversation}';

    /** A new entry: a message or a note (somebody joined or left, the conversation was closed) */
    public const string ENTRY_CREATED = 'entry.created';

    /** An entry that changed: a message deleted or hidden by the moderation */
    public const string ENTRY_CHANGED = 'entry.changed';

    public static function for(string $conversationId): string
    {
        return 'core.conversations.'.$conversationId;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function authorize(object $user, array $parameters): bool
    {
        $conversation = is_string($parameters['conversation'] ?? null) ? ConversationId::tryFrom($parameters['conversation']) : null;

        return $user instanceof UserModel
            && $conversation instanceof ConversationId
            && ! app(ImpersonationContextInterface::class)->isActive()
            && app(ConversationAccessInterface::class)->canRead((string) $user->id, $conversation);
    }
}
