<?php

declare(strict_types=1);

namespace App\Notifications\AccountDeletion;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Filament\Pages\ModulesPage;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * What the administration must know about accounts on their way out (core#1057), to whoever holds
 * PERMISSION, checked again when delivered. Numbers, dates, module names and source keys only, never
 * whose accounts they are. Each links to where what it tells of is put right, the modules page by default.
 */
abstract class AccountDeletionsNotification extends Notification implements HasMailCategory, HasSiteNotification, ShouldQueue
{
    use Queueable;

    /** Of the «Privacidad» page, admin only */
    public const string PERMISSION = 'privacy.manage';

    public const string ICON = 'triangle-alert';

    /** Key under account_deletion.notices */
    abstract protected function type(): string;

    /** How many accounts it is about */
    abstract protected function accounts(): int;

    /**
     * The replacements of its texts.
     *
     * @return array<string, string|int>
     */
    abstract protected function values(): array;

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', HasSiteNotification::CHANNEL];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return app(AuthorizationServiceInterface::class)->can($notifiable, self::PERMISSION);
    }

    public function mailCategory(): string
    {
        return CoreMailCategories::ACCOUNT_DELETIONS;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->text('subject'))
            ->line($this->text('body'))
            ->line($this->text('what_to_do'))
            ->action(__($this->action()), url($this->path()));
    }

    public function toSiteNotification(object $notifiable): SiteNotificationDTO
    {
        return new SiteNotificationDTO(
            title: $this->text('subject'),
            url: $this->path(),
            body: $this->text('body'),
            icon: self::ICON,
        );
    }

    /** Translation key of the button's text */
    protected function action(): string
    {
        return 'account_deletion.notices.action';
    }

    protected function path(): string
    {
        return ModulesPage::getUrl(isAbsolute: false);
    }

    private function text(string $line): string
    {
        return trans_choice('account_deletion.notices.'.$this->type().'.'.$line, $this->accounts(), ['count' => $this->accounts(), ...$this->values()]);
    }
}
