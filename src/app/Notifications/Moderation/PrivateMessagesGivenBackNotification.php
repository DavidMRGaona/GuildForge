<?php

declare(strict_types=1);

namespace App\Notifications\Moderation;

use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Infrastructure\Messaging\Services\MessagingRestrictions;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * To whoever has private messages back before the day they were told. Only whoever was told of the withdrawal.
 */
final class PrivateMessagesGivenBackNotification extends DecisionNotification implements HasSiteNotification
{
    public function via(): array
    {
        return ['mail', HasSiteNotification::CHANNEL];
    }

    protected function standsFor(UserModel $person): bool
    {
        return ! $person->trashed() && app(MessagingRestrictions::class)->endedEarlyAfterTelling($this->decisionId, (string) $person->id);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('moderation.messages_given_back.title'))
            ->line(__('moderation.messages_given_back.body'))
            ->action(__('moderation.open_messages'), url('/mensajes'));
    }

    public function toSiteNotification(object $notifiable): SiteNotificationDTO
    {
        return new SiteNotificationDTO(
            title: __('moderation.messages_given_back.title'),
            url: '/mensajes',
            icon: 'circle-check',
            private: true,
        );
    }
}
