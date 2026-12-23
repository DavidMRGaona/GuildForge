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
use App\Domain\Profiles\PublicName;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Infrastructure\Messaging\Services\ConversationContexts;
use App\Infrastructure\Messaging\Services\ConversationMailSubject;
use App\Infrastructure\Messaging\Services\ConversationReaders;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingConversationModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingParticipantModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\Support\LiteralMailLine;
use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * What the core's private message notices share (core#904, core#905): by mail and in the bell,
 * never with the text of any message. Everything is read again when it is delivered: the
 * conversation may be gone, the person may have left it or its party, its module may be gone, or
 * somebody may be impersonating. The bell row is private, so it is left out while impersonating.
 */
abstract class ConversationNotification extends Notification implements HasMailCategory, HasMailSubject, HasSiteNotification, ShouldQueue
{
    use Queueable;

    /** Type of the mail subject and of the bell rows: one conversation, muted on its own. */
    public const string SUBJECT_TYPE = ConversationMailSubject::TYPE;

    private ?MessagingConversationModel $conversation = null;

    /**
     * @param  string  $actorId  the account that wrote or added somebody
     * @param  string|null  $category  the mail category for this recipient; `core.messages` when null
     * @param  bool  $mail  whether this recipient gets it by mail too (a party's noticeRecipients())
     */
    public function __construct(
        public readonly string $conversationId,
        public readonly string $actorId,
        public readonly ?string $category = null,
        public readonly bool $mail = true,
    ) {
        // Only once the message or the people added are saved
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->mail ? ['mail', HasSiteNotification::CHANNEL] : [HasSiteNotification::CHANNEL];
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
        if (! $conversation instanceof MessagingConversationModel || $this->signer($notifiable, self::asWritten(...)) === null) {
            return false;
        }

        $userId = (string) $notifiable->id;
        if (! app(ConversationReaders::class)->readAs($userId, $conversation->id) instanceof MessagingParticipantModel) {
            return false;
        }

        // A context conversation still described for this reader by a module that is there
        if ($conversation->kind === ConversationKind::Context && $this->contextTitle($notifiable) === null) {
            return false;
        }

        return $this->stillWanted($userId);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->title($notifiable, self::asWritten(...)))
            ->line(LiteralMailLine::of(fn (Closure $literal): string => $this->title($notifiable, $literal)))
            ->line(__('messaging.notices.privacy'))
            ->action(__('messaging.notices.open'), url($this->path()));
    }

    public function toSiteNotification(object $notifiable): SiteNotificationDTO
    {
        return new SiteNotificationDTO(
            title: $this->title($notifiable, self::asWritten(...)),
            url: $this->path(),
            icon: 'message-circle',
            groupKey: self::SUBJECT_TYPE.':'.$this->conversationId,
            // A party signs without giving away who of it wrote; the core leaves its members out by hand
            actorId: $this->signsAsParty() ? null : $this->actorId,
            private: true,
        );
    }

    public function mailCategory(): string
    {
        return $this->category ?? CoreMailCategories::MESSAGES;
    }

    public function mailSubject(): MailSubjectDTO
    {
        return app(ConversationMailSubject::class)->of($this->conversationId);
    }

    /**
     * The notice's title, with every name and title passed through $literal: as written for the
     * subject and the bell, as text for the mail's line (LiteralMailLine).
     *
     * @param  Closure(string): string  $literal
     */
    abstract protected function title(object $notifiable, Closure $literal): string;

    /**
     * Whatever else the notice needs to still make sense for the person.
     */
    protected function stillWanted(string $userId): bool
    {
        return true;
    }

    /** Whether a party signs what the notice is about (core#905). */
    protected function signsAsParty(): bool
    {
        return false;
    }

    /**
     * Who signs, as the recipient sees it: the party's label or the account's public name; null when
     * it cannot be said (an anonymized author, a party that cannot be read).
     *
     * @param  Closure(string): string  $literal
     */
    protected function signer(object $notifiable, Closure $literal): ?string
    {
        $name = UserModel::query()->whereNull('anonymized_at')->whereKey($this->actorId)->value('display_name');

        return is_string($name) && ! PublicName::isMissing($name) ? $literal($name) : null;
    }

    protected function conversationTitle(): ?string
    {
        return $this->conversation()?->title;
    }

    /** The thing's title for this reader, from its module (core#905); null when it cannot be told. */
    protected function contextTitle(object $notifiable): ?string
    {
        $conversation = $this->conversation();
        if (! $conversation instanceof MessagingConversationModel || ! $notifiable instanceof UserModel) {
            return null;
        }

        return app(ConversationContexts::class)
            ->describe((string) $conversation->context_type, (string) $conversation->context_id, (string) $notifiable->id)
            ?->title;
    }

    protected function conversation(): ?MessagingConversationModel
    {
        return $this->conversation ??= MessagingConversationModel::query()->find($this->conversationId);
    }

    /** A name or title where no Markdown reads it: the subject and the bell */
    protected static function asWritten(string $text): string
    {
        return $text;
    }

    private function path(): string
    {
        return '/mensajes/'.$this->conversationId;
    }
}
