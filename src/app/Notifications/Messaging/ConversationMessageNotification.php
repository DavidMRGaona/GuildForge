<?php

declare(strict_types=1);

namespace App\Notifications\Messaging;

use App\Domain\Messaging\Enums\ConversationKind;
use App\Domain\Messaging\Enums\EntryKind;
use App\Domain\Messaging\Enums\ParticipantKind;
use App\Infrastructure\Messaging\Services\ConversationParties;
use App\Infrastructure\Messaging\Services\ConversationReaders;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingParticipantModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * A new message (core#904): claimed by NotifyConversationEntryJob, so a reader gets one until they
 * read the conversation; dropped when they have read it meanwhile, or the message is gone. In a
 * context conversation (core#905) it names the thing as its module describes it for the reader, and
 * a party signs with its label: «La dirección de la campaña te ha escrito: Tu solicitud a «La tumba»».
 */
final class ConversationMessageNotification extends ConversationNotification
{
    private ?MessagingEntryModel $entry = null;

    private ?MessagingParticipantModel $signerRow = null;

    private bool $signerRead = false;

    public function __construct(
        string $conversationId,
        public readonly int $number,
        string $authorId,
        ?string $category = null,
        bool $mail = true,
    ) {
        parent::__construct($conversationId, $authorId, $category, $mail);
    }

    /**
     * @param  Closure(string): string  $literal
     */
    protected function title(object $notifiable, Closure $literal): string
    {
        $signer = $this->signer($notifiable, $literal) ?? (string) __('messaging.notices.someone');

        if ($this->conversation()?->kind === ConversationKind::Context) {
            $title = $literal($this->contextTitle($notifiable) ?? '');
            // Somebody who reads as a party is answered; anybody else is written to
            $asParty = $notifiable instanceof UserModel
                && app(ConversationReaders::class)->readAs((string) $notifiable->id, $this->conversationId)?->kind === ParticipantKind::Party;

            return (string) __($asParty ? 'messaging.notices.answered_context' : 'messaging.notices.wrote_context', ['name' => $signer, 'title' => $title]);
        }

        $title = $this->conversationTitle();

        return $title === null || trim($title) === ''
            ? (string) __('messaging.notices.wrote', ['name' => $signer])
            : (string) __('messaging.notices.wrote_in', ['name' => $signer, 'title' => $literal($title)]);
    }

    /**
     * @param  Closure(string): string  $literal
     */
    protected function signer(object $notifiable, Closure $literal): ?string
    {
        $party = $this->signerRow();
        if (! $party instanceof MessagingParticipantModel) {
            return parent::signer($notifiable, $literal);
        }

        $label = app(ConversationParties::class)->label((string) $party->party_type, (string) $party->party_id);

        return $label === null ? null : $literal($label);
    }

    protected function signsAsParty(): bool
    {
        return $this->signerRow() instanceof MessagingParticipantModel;
    }

    protected function stillWanted(string $userId): bool
    {
        // Deleted or hidden by the moderation in the meantime: nothing to tell
        $entry = $this->entry();
        if (! $entry instanceof MessagingEntryModel || $entry->deleted_at !== null || $entry->hidden_at !== null) {
            return false;
        }

        // Read in the meantime: nothing to tell
        $readThrough = DB::table('messaging_reads')
            ->where('conversation_id', $this->conversationId)
            ->where('user_id', $userId)
            ->value('read_through');

        return (int) $readThrough < $this->number;
    }

    private function entry(): ?MessagingEntryModel
    {
        return $this->entry ??= MessagingEntryModel::query()
            ->where('conversation_id', $this->conversationId)
            ->where('number', $this->number)
            ->where('kind', EntryKind::Message->value)
            ->first();
    }

    /** The party that signs the message, if a party does. */
    private function signerRow(): ?MessagingParticipantModel
    {
        if ($this->signerRead) {
            return $this->signerRow;
        }

        $this->signerRead = true;
        $participantId = $this->entry()?->participant_id;

        return $this->signerRow = $participantId === null ? null : MessagingParticipantModel::query()
            ->whereKey($participantId)
            ->where('kind', ParticipantKind::Party->value)
            ->first();
    }
}
