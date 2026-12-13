<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Realtime;

use App\Application\Realtime\Services\RealtimeConfigurationInterface;
use App\Application\Realtime\Services\RealtimePublisherInterface;
use App\Infrastructure\Messaging\Services\ConversationReaders;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The one place private messages announce themselves in real time (core#907). Only numbers travel:
 * the page asks for what changed through its usual request, which checks access again. The
 * publisher sends after the commit and never while impersonating; with real time off nothing is
 * read or sent, and a failure here never costs the write that called it.
 */
final readonly class MessagingRealtime
{
    public function __construct(
        private RealtimeConfigurationInterface $configuration,
        private RealtimePublisherInterface $publisher,
        private ConversationReaders $readers,
    ) {}

    /** The conversation's channel for the page, or null with real time off. */
    public function conversationChannel(string $conversationId): ?string
    {
        return $this->enabled() ? ConversationRealtimeChannel::for($conversationId) : null;
    }

    /** The account's inbox channel for the envelope, or null with real time off. */
    public function inboxChannel(string $userId): ?string
    {
        return $this->enabled() ? MessagesRealtimeChannel::for($userId) : null;
    }

    /**
     * Entry $number was written (a message or a note): the conversation hears its number and every
     * reader now, plus $alsoTell (whoever just left), hears their inbox changed.
     *
     * @param  list<string>  $alsoTell
     */
    public function entryCreated(string $conversationId, int $number, array $alsoTell = []): void
    {
        if (! $this->enabled()) {
            return;
        }

        try {
            $this->publisher->publish(ConversationRealtimeChannel::for($conversationId), ConversationRealtimeChannel::ENTRY_CREATED, ['number' => $number]);
            $this->tellInboxes([...$this->readers->readers($conversationId), ...$alsoTell]);
        } catch (Throwable $exception) {
            $this->warn($conversationId, $exception);
        }
    }

    /** Entry $number changed (deleted or hidden): the conversation hears its number. */
    public function entryChanged(string $conversationId, int $number): void
    {
        if (! $this->enabled()) {
            return;
        }

        try {
            $this->publisher->publish(ConversationRealtimeChannel::for($conversationId), ConversationRealtimeChannel::ENTRY_CHANGED, ['number' => $number]);
        } catch (Throwable $exception) {
            $this->warn($conversationId, $exception);
        }
    }

    /**
     * Those accounts' inboxes changed (they read, they left a conversation that went away).
     *
     * @param  list<string>  $userIds
     */
    public function inboxChanged(array $userIds): void
    {
        if (! $this->enabled()) {
            return;
        }

        try {
            $this->tellInboxes($userIds);
        } catch (Throwable $exception) {
            Log::warning('Private messages could not be announced in real time.', ['exception' => $exception::class]);
        }
    }

    /**
     * @param  list<string>  $userIds
     */
    private function tellInboxes(array $userIds): void
    {
        foreach (array_unique(array_map(strtolower(...), $userIds)) as $userId) {
            $this->publisher->publish(MessagesRealtimeChannel::for($userId), MessagesRealtimeChannel::INBOX_CHANGED);
        }
    }

    private function enabled(): bool
    {
        try {
            return $this->configuration->enabled();
        } catch (Throwable) {
            return false;
        }
    }

    private function warn(string $conversationId, Throwable $exception): void
    {
        Log::warning('Private messages could not be announced in real time.', [
            'conversation_id' => $conversationId,
            'exception' => $exception::class,
        ]);
    }
}
