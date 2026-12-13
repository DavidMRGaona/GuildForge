<?php

declare(strict_types=1);

namespace App\Notifications\Messaging;

use App\Domain\Messaging\Enums\EntryKind;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use Illuminate\Support\Facades\DB;

/**
 * A new message in a free conversation (core#904). Claimed by NotifyConversationEntryJob, so a
 * reader gets one until they read the conversation; dropped when they have read it meanwhile.
 */
final class ConversationMessageNotification extends ConversationNotification
{
    public function __construct(
        string $conversationId,
        public readonly int $number,
        string $authorId,
    ) {
        parent::__construct($conversationId, $authorId);
    }

    protected function title(bool $escaped): string
    {
        $name = $this->escape($this->actorName() ?? (string) __('messaging.notices.someone'), $escaped);
        $title = $this->conversationTitle();

        return $title === null || trim($title) === ''
            ? (string) __('messaging.notices.wrote', ['name' => $name])
            : (string) __('messaging.notices.wrote_in', ['name' => $name, 'title' => $this->escape($title, $escaped)]);
    }

    protected function stillWanted(string $userId): bool
    {
        // Deleted or hidden by the moderation in the meantime: nothing to tell
        $message = MessagingEntryModel::query()
            ->where('conversation_id', $this->conversationId)
            ->where('number', $this->number)
            ->where('kind', EntryKind::Message->value)
            ->whereNull('deleted_at')
            ->whereNull('hidden_at')
            ->exists();
        if (! $message) {
            return false;
        }

        // Read in the meantime: nothing to tell
        $readThrough = DB::table('messaging_reads')
            ->where('conversation_id', $this->conversationId)
            ->where('user_id', $userId)
            ->value('read_through');

        return (int) $readThrough < $this->number;
    }
}
