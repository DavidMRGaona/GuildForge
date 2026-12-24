<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Jobs;

use App\Domain\Messaging\Enums\ConversationKind;
use App\Domain\Messaging\Enums\EntryKind;
use App\Domain\Messaging\Enums\ParticipantKind;
use App\Domain\Messaging\ValueObjects\ParticipantRef;
use App\Domain\Profiles\PublicName;
use App\Infrastructure\Messaging\Services\ConversationContexts;
use App\Infrastructure\Messaging\Services\ConversationParties;
use App\Infrastructure\Messaging\Services\ConversationReaders;
use App\Infrastructure\Messaging\Services\MessagingReads;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingConversationModel;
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
 * on another side from the author (core#905: never the other members of the party they wrote as)
 * gets one notice until they read the conversation, claimed in `messaging_reads`.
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

    public function handle(MessagingReads $reads, ConversationReaders $readers, ConversationContexts $contexts, ConversationParties $parties): void
    {
        // Deleted, hidden or gone with its conversation before the job ran: nothing to tell
        $message = MessagingEntryModel::query()
            ->where('conversation_id', $this->conversationId)
            ->where('number', $this->number)
            ->where('kind', EntryKind::Message->value)
            ->whereNull('deleted_at')
            ->whereNull('hidden_at')
            ->first();
        $conversation = MessagingConversationModel::query()->find($this->conversationId);
        $signer = $message?->participant_id === null ? null : MessagingParticipantModel::query()->find($message->participant_id);
        if (! $message instanceof MessagingEntryModel || ! $conversation instanceof MessagingConversationModel || ! $signer instanceof MessagingParticipantModel) {
            return;
        }

        // A notice that would be dropped on delivery never takes a reader's claim: an author without a
        // public name signing as themselves, a party that cannot be read, a module that is gone
        $context = $conversation->kind === ConversationKind::Context ? (string) $conversation->context_type : null;
        if ($context !== null && ! $contexts->isAvailable($context)) {
            return;
        }
        if ($signer->kind === ParticipantKind::Party
            ? $parties->label((string) $signer->party_type, (string) $signer->party_id) === null
            : ! $this->authorHasPublicName()) {
            return;
        }

        // Every reader on another side: neither the author nor the other members of the party they wrote as
        foreach ($readers->othersThan($this->authorId, $signer) as $userId) {
            // People only: the scope leaves bots out, and deactivated accounts are not found
            $reader = UserModel::query()->whereNull('anonymized_at')->find($userId);
            $readsAs = $readers->readAs($userId, $this->conversationId);
            if (! $reader instanceof UserModel || ! $readsAs instanceof MessagingParticipantModel) {
                continue;
            }

            [$category, $mail] = $this->deliveryFor($readsAs, $userId, $context, $readers, $contexts, $parties);
            if ($context !== null && $category === null) {
                continue;
            }

            $previous = $reads->notifiedThrough($this->conversationId, $userId);
            if (! $reads->claimNotice($this->conversationId, $userId, $this->number)) {
                continue;
            }

            try {
                $reader->notify(new ConversationMessageNotification($this->conversationId, $this->number, $this->authorId, $category, $mail));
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
     * The mail category and whether to mail, for a reader: `core.messages` and always in a free
     * conversation; in a context one, what the module says for the participant they read as, and by
     * mail only for a party's noticeRecipients() (the bell and push go to every member).
     *
     * @return array{0: string|null, 1: bool}
     */
    private function deliveryFor(MessagingParticipantModel $readsAs, string $userId, ?string $context, ConversationReaders $readers, ConversationContexts $contexts, ConversationParties $parties): array
    {
        if ($context === null) {
            return [null, true];
        }

        $ref = $readers->refOf($readsAs);
        $category = $ref instanceof ParticipantRef ? $contexts->mailCategory($context, $ref) : null;
        $mail = $readsAs->kind === ParticipantKind::Account
            || in_array($userId, $parties->noticeRecipients((string) $readsAs->party_type, (string) $readsAs->party_id), true);

        return [$category, $mail];
    }

    private function authorHasPublicName(): bool
    {
        $name = UserModel::query()->whereNull('anonymized_at')->whereKey($this->authorId)->value('display_name');

        return is_string($name) && ! PublicName::isMissing($name);
    }
}
