<?php

declare(strict_types=1);

namespace App\Notifications\Messaging;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\Mail\Contracts\HasMailSubject;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Domain\Messaging\Enums\ConversationKind;
use App\Domain\Messaging\Enums\ParticipantKind;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Infrastructure\Messaging\Services\ConversationMailSubject;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingConversationModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingParticipantModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\Support\EscapesMarkdown;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * What the core's private message notices share (core#904): a free conversation's notice, by mail
 * and in the bell, never with the text of any message. Everything is read again when it is
 * delivered: the conversation may be gone, the person may have left it, or somebody may be
 * impersonating. The bell row is private, so it is left out while impersonating.
 */
abstract class ConversationNotification extends Notification implements HasMailCategory, HasMailSubject, HasSiteNotification, ShouldQueue
{
    use Queueable;

    /** Type of the mail subject and of the bell rows: one conversation, muted on its own. */
    public const string SUBJECT_TYPE = ConversationMailSubject::TYPE;

    private ?MessagingConversationModel $conversation = null;

    public function __construct(
        public readonly string $conversationId,
        public readonly string $actorId,
    ) {
        // Only once the message or the people added are saved
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', HasSiteNotification::CHANNEL];
    }

    /**
     * Applies to the mail and to the bell alike.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        if (! $notifiable instanceof UserModel || app(ImpersonationContextInterface::class)->isActive()) {
            return false;
        }

        $conversation = $this->conversation();

        return $conversation instanceof MessagingConversationModel
            && $conversation->kind === ConversationKind::Free
            && $this->actorName() !== null
            && $this->stillReads((string) $notifiable->id)
            && $this->stillWanted((string) $notifiable->id);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->title(escaped: false))
            ->line($this->title(escaped: true))
            ->line(__('messaging.notices.privacy'))
            ->action(__('messaging.notices.open'), url($this->path()));
    }

    public function toSiteNotification(object $notifiable): SiteNotificationDTO
    {
        return new SiteNotificationDTO(
            title: $this->title(escaped: false),
            url: $this->path(),
            icon: 'message-circle',
            groupKey: self::SUBJECT_TYPE.':'.$this->conversationId,
            actorId: $this->actorId,
            private: true,
        );
    }

    public function mailCategory(): string
    {
        return CoreMailCategories::MESSAGES;
    }

    public function mailSubject(): MailSubjectDTO
    {
        return app(ConversationMailSubject::class)->of($this->conversationId);
    }

    /**
     * The notice's title, with names and title escaped for the mail's Markdown when $escaped.
     */
    abstract protected function title(bool $escaped): string;

    /**
     * Whatever else the notice needs to still make sense for the person.
     */
    protected function stillWanted(string $userId): bool
    {
        return true;
    }

    protected function conversationTitle(): ?string
    {
        return $this->conversation()?->title;
    }

    protected function actorName(): ?string
    {
        $name = UserModel::query()->whereNull('anonymized_at')->whereKey($this->actorId)->value('display_name');

        return is_string($name) && trim($name) !== '' ? $name : null;
    }

    protected function escape(string $text, bool $escaped): string
    {
        return $escaped ? EscapesMarkdown::escape($text) : $text;
    }

    private function path(): string
    {
        return '/mensajes/'.$this->conversationId;
    }

    private function stillReads(string $userId): bool
    {
        return MessagingParticipantModel::query()
            ->where('conversation_id', $this->conversationId)
            ->where('kind', ParticipantKind::Account->value)
            ->where('user_id', $userId)
            ->exists();
    }

    private function conversation(): ?MessagingConversationModel
    {
        return $this->conversation ??= MessagingConversationModel::query()->find($this->conversationId);
    }
}
