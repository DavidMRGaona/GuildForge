<?php

declare(strict_types=1);

namespace App\Notifications\Moderation;

use App\Application\Services\TimezoneServiceInterface;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Infrastructure\Messaging\Services\MessagingRestrictions;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingRestrictionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;

/**
 * To whoever the moderation withdrew private messages from: why and until when. The day is the one they can
 * write again, which another withdrawal in force may put further away.
 */
final class PrivateMessagesWithdrawnNotification extends DecisionNotification implements HasSiteNotification
{
    private ?MessagingRestrictionModel $withdrawal = null;

    private ?Carbon $until = null;

    public function via(): array
    {
        return ['mail', HasSiteNotification::CHANNEL];
    }

    protected function standsFor(UserModel $person): bool
    {
        if ($person->trashed()) {
            return false;
        }

        $restrictions = app(MessagingRestrictions::class);
        $this->until = $restrictions->until((string) $person->id);
        // The claim last: once claimed it is told, so that nobody hears only that they have them back
        $this->withdrawal = $this->until instanceof Carbon ? $restrictions->claimNotice($this->decisionId, (string) $person->id) : null;

        return $this->withdrawal instanceof MessagingRestrictionModel;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject($this->title())
            ->line(__('moderation.messages_withdrawn.body', ['until' => $this->until()]));

        return $this->explain($mail, $this->reason())
            ->action(__('moderation.open_messages'), url('/mensajes'));
    }

    public function toSiteNotification(object $notifiable): SiteNotificationDTO
    {
        return new SiteNotificationDTO(
            title: $this->title(),
            url: '/mensajes',
            body: $this->explanation($this->reason()),
            icon: 'ban',
            private: true,
        );
    }

    private function title(): string
    {
        return __('moderation.messages_withdrawn.title', ['until' => $this->until()]);
    }

    private function reason(): string
    {
        return (string) ($this->withdrawal ?? MessagingRestrictionModel::query()->findOrFail($this->decisionId))->reason;
    }

    private function until(): string
    {
        return app(TimezoneServiceInterface::class)->format($this->until ?? MessagingRestrictionModel::query()->findOrFail($this->decisionId)->until);
    }
}
