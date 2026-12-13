<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Realtime;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Realtime\Contracts\RealtimeChannelInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;

/**
 * Each account's own inbox channel (core#907): a message without content when something new is
 * written in one of its conversations or when it reads one, after which the envelope asks for its
 * counter. Only the account itself listens, never while impersonating (asked on each check: the
 * registry keeps one instance for good).
 */
final readonly class MessagesRealtimeChannel implements RealtimeChannelInterface
{
    public const string NAME = 'core.messages.{user}';

    public const string INBOX_CHANGED = 'inbox.changed';

    public static function for(string $userId): string
    {
        return 'core.messages.'.$userId;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function authorize(object $user, array $parameters): bool
    {
        return $user instanceof UserModel
            && is_string($parameters['user'] ?? null)
            && hash_equals((string) $user->id, $parameters['user'])
            && ! app(ImpersonationContextInterface::class)->isActive();
    }
}
