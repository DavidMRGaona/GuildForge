<?php

declare(strict_types=1);

namespace App\Notifications\Messaging;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\Mail\Contracts\HasMailSubject;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\Messaging\Services\MessageModerationInterface;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Filament\Pages\MessageReportsPage;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingReportModel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A private message was reported (core#906), to whoever may moderate. It says nothing of the message,
 * the conversation or who reported it: the panel shows the frozen copy. Mailed only for the first
 * open report of a message; checked again when delivered (the permission, a report still open).
 */
final class MessageReportedNotification extends Notification implements HasMailCategory, HasMailSubject, HasSiteNotification, ShouldQueue
{
    use Queueable;

    /** One subject per reported message: resolving its reports marks the notices read for everybody */
    public const string SUBJECT_TYPE = 'core.message-report';

    public function __construct(
        public readonly string $messageId,
        public readonly bool $mail,
    ) {
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->mail ? ['mail', HasSiteNotification::CHANNEL] : [HasSiteNotification::CHANNEL];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return app(AuthorizationServiceInterface::class)->can($notifiable, MessageModerationInterface::PERMISSION)
            && MessagingReportModel::query()->where('message_id', $this->messageId)->whereNull('resolution')->exists();
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('messaging.reports.notice_title'))
            ->line(__('messaging.reports.notice_body'))
            ->action(__('messaging.reports.notice_action'), url($this->path()));
    }

    public function toSiteNotification(object $notifiable): SiteNotificationDTO
    {
        return new SiteNotificationDTO(
            title: __('messaging.reports.notice_title'),
            url: $this->path(),
            icon: 'flag',
            groupKey: 'core.message-reports',
        );
    }

    public function mailCategory(): string
    {
        return CoreMailCategories::MESSAGE_REPORTS;
    }

    public function mailSubject(): MailSubjectDTO
    {
        return new MailSubjectDTO(self::SUBJECT_TYPE, $this->messageId, (string) __('messaging.reports.subject_label'), 'messaging.reports.subject_type');
    }

    private function path(): string
    {
        return MessageReportsPage::getUrl(isAbsolute: false);
    }
}
