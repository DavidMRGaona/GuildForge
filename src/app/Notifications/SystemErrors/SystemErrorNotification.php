<?php

declare(strict_types=1);

namespace App\Notifications\SystemErrors;

use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Application\SystemErrors\DTOs\SystemErrorNoticeDTO;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * A server error seen for the first time, or one marked as resolved that came back (core#955).
 */
final class SystemErrorNotification extends SystemErrorsNotification
{
    public function __construct(
        public readonly SystemErrorNoticeDTO $error,
        public readonly bool $returned,
    ) {}

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__($this->key('subject')))
            ->line(__($this->key('body')))
            ->line(self::mailLine($this->error))
            ->action(__('system_errors.notices.action'), url($this->path()));
    }

    public function toSiteNotification(object $notifiable): SiteNotificationDTO
    {
        return new SiteNotificationDTO(
            title: __($this->key('site_title'), ['class' => self::shortClass($this->error->exceptionClass)]),
            url: $this->path(),
            body: self::plainLine($this->error),
            icon: self::ICON,
        );
    }

    private function key(string $name): string
    {
        return 'system_errors.notices.'.($this->returned ? 'returned' : 'new').'.'.$name;
    }
}
