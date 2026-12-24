<?php

declare(strict_types=1);

namespace App\Notifications\AccountDeletion;

use App\Application\AccountDeletion\DTOs\AccountDeletionDTO;
use App\Application\AccountDeletion\Services\AccountDeletionInterface;
use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\AccountDeletion\Enums\AccountDeletionReason;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Notifications\Support\LiteralMailLine;
use Closure;
use DateTimeImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * To the owner of an account just deactivated on its way out (core#1057): when its data goes and the
 * signed link that brings it back until then. Always mailed: if it was not them, it is how they learn
 * it. The account is already deactivated when it is sent. Texts in account_deletion.mail.<reason>.
 */
final class AccountDeletionRequestedNotification extends Notification implements HasMailCategory, ShouldQueue
{
    use Queueable;

    public const string CANCEL_ROUTE = 'account-deletion.cancel';

    /** @var (Closure(): void)|null null in the queue, which cannot keep it */
    private ?Closure $onSent = null;

    /**
     * @param  string  $dueAt  ISO 8601 instant its data goes, shown in the display zone
     * @param  bool  $associationMember  a member of the association, or it could not be told: they are told it does not end the membership
     */
    public function __construct(
        public readonly string $siteName,
        public readonly string $deletionId,
        public readonly AccountDeletionReason $reason,
        public readonly string $dueAt,
        public readonly bool $associationMember,
    ) {}

    /**
     * One to send at once, never queued, that says when it has left.
     *
     * @param  Closure(): void  $onSent
     */
    public function telling(Closure $onSent): self
    {
        $notification = clone $this;
        $notification->onSent = $onSent;

        return $notification;
    }

    /** Laravel calls it once the channel has answered: no answer means no mail left */
    public function afterSending(object $notifiable, string $channel, mixed $response): void
    {
        if ($response !== null && $this->onSent instanceof Closure) {
            ($this->onSent)();
        }
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** Cancelled, or restored by the administration, before the queue got to it: nothing to say */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return app(AccountDeletionInterface::class)->cancellable($this->deletionId) instanceof AccountDeletionDTO;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $due = new DateTimeImmutable($this->dueAt);
        $key = 'account_deletion.mail.'.$this->reason->value;

        $mail = (new MailMessage)
            ->subject(__($key.'.subject', ['site' => $this->siteName]))
            ->line(LiteralMailLine::of(fn (Closure $literal): string => (string) __($key.'.body', ['site' => $literal($this->siteName)])));

        if ($this->associationMember) {
            $mail->line(__('account_deletion.mail.member'));
        }

        return $mail
            ->line(__('account_deletion.mail.until', ['when' => app(TimezoneServiceInterface::class)->format($due)]))
            ->action(__('account_deletion.mail.action'), $this->cancelUrl($due))
            ->line(__($key.'.closing'));
    }

    public function mailCategory(): string
    {
        return CoreMailCategories::ACCOUNT_SECURITY;
    }

    private function cancelUrl(DateTimeImmutable $due): string
    {
        return URL::temporarySignedRoute(self::CANCEL_ROUTE, $due, ['deletion' => $this->deletionId]);
    }
}
