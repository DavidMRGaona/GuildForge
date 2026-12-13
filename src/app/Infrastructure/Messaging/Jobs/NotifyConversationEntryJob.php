<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Jobs;

use App\Domain\Messaging\Enums\EntryKind;
use App\Domain\Messaging\Enums\ParticipantKind;
use App\Infrastructure\Messaging\Services\MessagingReads;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingParticipantModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\Messaging\ConversationMessageNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells the readers of a conversation about a new message, after the commit (core#904): each reader
 * but the author gets one notice until they read the conversation, claimed in `messaging_reads`.
 * Logs carry the conversation and the account ids only, never the text or the title.
 */
final class NotifyConversationEntryJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly string $conversationId,
        public readonly int $number,
        public readonly string $authorId,
    ) {}

    public function handle(MessagingReads $reads): void
    {
        // Deleted, hidden or gone with its conversation before the job ran: nothing to tell
        $message = MessagingEntryModel::query()
            ->where('conversation_id', $this->conversationId)
            ->where('number', $this->number)
            ->where('kind', EntryKind::Message->value)
            ->whereNull('deleted_at')
            ->whereNull('hidden_at')
            ->exists();

        // A notice that would be dropped on delivery never takes a reader's claim
        $author = UserModel::query()->whereNull('anonymized_at')->whereKey($this->authorId)->value('display_name');
        if (! $message || ! is_string($author) || trim($author) === '') {
            return;
        }

        foreach ($this->readers() as $userId) {
            // People only: the scope leaves bots out, and deactivated accounts are not found
            $reader = UserModel::query()->whereNull('anonymized_at')->find($userId);
            if (! $reader instanceof UserModel) {
                continue;
            }

            $previous = $reads->notifiedThrough($this->conversationId, $userId);
            if (! $reads->claimNotice($this->conversationId, $userId, $this->number)) {
                continue;
            }

            try {
                $reader->notify(new ConversationMessageNotification($this->conversationId, $this->number, $this->authorId));
            } catch (Throwable $exception) {
                // Not sent: the claim goes back, so the next message tells them
                $reads->releaseNotice($this->conversationId, $userId, $this->number, $previous);
                Log::warning('A private message notice could not be sent.', [
                    'conversation_id' => $this->conversationId,
                    'user_id' => $userId,
                    'exception' => $exception::class,
                ]);
            }
        }
    }

    /**
     * The accounts that read the conversation, but the author.
     *
     * @return list<string>
     */
    private function readers(): array
    {
        return array_values(array_unique(array_map(
            static fn (mixed $id): string => (string) $id,
            MessagingParticipantModel::query()
                ->where('conversation_id', $this->conversationId)
                ->where('kind', ParticipantKind::Account->value)
                ->whereNotNull('user_id')
                ->where('user_id', '!=', $this->authorId)
                ->pluck('user_id')
                ->all(),
        )));
    }
}
