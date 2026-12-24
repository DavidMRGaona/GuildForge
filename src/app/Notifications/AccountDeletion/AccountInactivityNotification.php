<?php

declare(strict_types=1);

namespace App\Notifications\AccountDeletion;

use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\Services\TimezoneServiceInterface;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Notifications\Support\LiteralMailLine;
use Closure;
use DateTimeImmutable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To the owner of an account nobody uses (core#1060): until when they can sign in to keep it. By mail only,
 * whoever sees the bell is using the account. Never queued: InactiveAccounts has to know whether it left.
 * Texts in account_deletion.inactivity.
 */
final class AccountInactivityNotification extends Notification implements HasMailCategory
{
    /**
     * @param  string  $leavesAt  ISO 8601 instant the account may be deactivated from, shown in the display zone
     * @param  Closure(): void  $onSent  called once the mail has left
     */
    public function __construct(
        public readonly string $siteName,
        public readonly string $leavesAt,
        private readonly Closure $onSent,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** Laravel calls it once the channel has answered: no answer means no mail left */
    public function afterSending(object $notifiable, string $channel, mixed $response): void
    {
        if ($response !== null) {
            ($this->onSent)();
        }
    }

    public function toMail(object $notifiable): MailMessage
    {
        $when = app(TimezoneServiceInterface::class)->format(new DateTimeImmutable($this->leavesAt));

        return (new MailMessage)
            ->subject(__('account_deletion.inactivity.subject', ['site' => $this->siteName]))
            ->line(LiteralMailLine::of(fn (Closure $literal): string => (string) __('account_deletion.inactivity.body', ['site' => $literal($this->siteName)])))
            ->line(__('account_deletion.inactivity.until', ['when' => $when]))
            ->action(__('account_deletion.inactivity.action'), route('login'))
            ->line(__('account_deletion.inactivity.password'))
            ->line(__('account_deletion.inactivity.closing'));
    }

    public function mailCategory(): string
    {
        return CoreMailCategories::ACCOUNT;
    }
}
