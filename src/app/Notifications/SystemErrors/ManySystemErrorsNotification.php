<?php

declare(strict_types=1);

namespace App\Notifications\SystemErrors;

use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Domain\SystemErrors\SystemErrorRules;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * More new server errors within an hour than SystemErrorRules::NOTICES_PER_HOUR (core#955): one notice
 * for all of them instead of one each, at most once an hour.
 */
final class ManySystemErrorsNotification extends SystemErrorsNotification
{
    public function __construct(
        public readonly int $errors,
    ) {}

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('system_errors.notices.many.subject'))
            ->line(trans_choice('system_errors.notices.many.body', $this->errors, [
                'count' => $this->errors,
                'limit' => SystemErrorRules::NOTICES_PER_HOUR,
            ]))
            ->line(__('system_errors.notices.many.more'))
            ->action(__('system_errors.notices.action'), url($this->path()));
    }

    public function toSiteNotification(object $notifiable): SiteNotificationDTO
    {
        return new SiteNotificationDTO(
            title: trans_choice('system_errors.notices.many.site_title', $this->errors, ['count' => $this->errors]),
            url: $this->path(),
            icon: self::ICON,
        );
    }
}
