<?php

declare(strict_types=1);

namespace App\Notifications\Moderation;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Infrastructure\Moderation\ReviewAddress;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\Support\LiteralMailLine;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Tells somebody of a decision about them, why, and how to ask for it to be looked at again (core#1317). It
 * never says who decided it, who reported it nor what a message said. It carries the id of the decision only:
 * everything is read when it is delivered, and nothing leaves when it is no longer true. What it says is read in
 * shouldSend(), never while it is written: the bell's channel drops a notice that fails there, without a retry.
 *
 * Sent through DecisionNotices, which queues each channel on its own.
 */
abstract class DecisionNotification extends Notification implements HasMailCategory
{
    private ?string $reviewAddress = null;

    public function __construct(public readonly string $decisionId) {}

    /**
     * @return list<string>
     */
    abstract public function via(): array;

    abstract public function toMail(object $notifiable): MailMessage;

    /** Whether the decision still stands and this person is to be told of it now. It reads whatever the notice says */
    abstract protected function standsFor(UserModel $person): bool;

    public function shouldSend(object $notifiable, string $channel): bool
    {
        $this->reviewAddress = app(ReviewAddress::class)->get();

        return $notifiable instanceof UserModel
            && $notifiable->anonymized_at === null
            && ! $notifiable->isBot()
            && ! app(ImpersonationContextInterface::class)->isActive()
            && $this->standsFor($notifiable);
    }

    public function mailCategory(): string
    {
        return CoreMailCategories::DECISIONS;
    }

    /** The reason, as written, and how to ask for a review */
    protected function explain(MailMessage $mail, string $reason): MailMessage
    {
        $address = $this->reviewAddress;

        return $mail
            ->line(LiteralMailLine::translated('moderation.reason', ['reason' => $reason]))
            ->line($address === null ? __('moderation.review') : LiteralMailLine::translated('moderation.review_at', ['email' => $address]));
    }

    /**
     * The bell keeps fewer characters than a reason may have: the reason is cut (the mail has it whole), never
     * how to ask for a review.
     */
    protected function explanation(string $reason): string
    {
        $address = $this->reviewAddress;
        $review = (string) ($address === null ? __('moderation.review') : __('moderation.review_at', ['email' => $address]));
        $text = Str::squish($reason);
        // Another sentence follows it on the same line
        if (preg_match('/[.!?…]$/u', $text) !== 1) {
            $text .= '.';
        }

        $room = max(0, SiteNotificationDTO::BODY_MAX_LENGTH - mb_strlen(__('moderation.reason', ['reason' => '']).' '.$review));

        return __('moderation.reason', ['reason' => mb_strlen($text) > $room ? rtrim(mb_substr($text, 0, max(0, $room - 1))).'…' : $text]).' '.$review;
    }
}
