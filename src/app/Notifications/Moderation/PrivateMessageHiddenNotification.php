<?php

declare(strict_types=1);

namespace App\Notifications\Moderation;

use App\Application\Services\TimezoneServiceInterface;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Infrastructure\Messaging\Services\ConversationReaders;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingParticipantModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * To the author of a private message the moderation hid. It says when it was written, never its text nor the
 * conversation's title. The row of the bell is private, like every other about private messages.
 */
final class PrivateMessageHiddenNotification extends DecisionNotification implements HasSiteNotification
{
    private ?MessagingEntryModel $message = null;

    public function via(): array
    {
        return ['mail', HasSiteNotification::CHANNEL];
    }

    protected function standsFor(UserModel $person): bool
    {
        $message = MessagingEntryModel::query()->find($this->decisionId);

        // Deleted by its author before it was hidden: nothing was taken from them
        if ($person->trashed()
            || ! $message instanceof MessagingEntryModel
            || $message->author_user_id !== (string) $person->id
            || $message->hidden_at === null
            || $message->hidden_reason === null
            || $message->deleted_at !== null) {
            return false;
        }

        $this->message = $message;

        return true;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $writtenAt = $this->message()->created_at;
        $reads = $this->stillReads($notifiable);

        $mail = (new MailMessage)
            ->subject(__('moderation.message_hidden.title'))
            ->line($writtenAt === null
                ? __('moderation.message_hidden.body')
                : __('moderation.message_hidden.body_written_at', ['when' => app(TimezoneServiceInterface::class)->format($writtenAt)]));

        return $this->explain($mail, (string) $this->message()->hidden_reason)
            ->action(__($reads ? 'moderation.message_hidden.open' : 'moderation.open_messages'), url($this->path($reads)));
    }

    public function toSiteNotification(object $notifiable): SiteNotificationDTO
    {
        return new SiteNotificationDTO(
            title: __('moderation.message_hidden.title'),
            url: $this->path($this->stillReads($notifiable)),
            body: $this->explanation((string) $this->message()->hidden_reason),
            icon: 'ban',
            private: true,
        );
    }

    /** Read once per delivery, in shouldSend(): what it said yes to is what goes out */
    private function message(): MessagingEntryModel
    {
        return $this->message ??= MessagingEntryModel::query()->findOrFail($this->decisionId);
    }

    private function stillReads(object $notifiable): bool
    {
        return $notifiable instanceof UserModel
            && app(ConversationReaders::class)->readAs((string) $notifiable->id, $this->message()->conversation_id) instanceof MessagingParticipantModel;
    }

    private function path(bool $reads): string
    {
        return $reads ? '/mensajes/'.$this->message()->conversation_id : '/mensajes';
    }
}
