<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Listeners;

use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\Mail\Contracts\IsMailDigest;
use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Mail\Services\MailDigestServiceInterface;
use App\Application\Mail\Services\MailPreferenceServiceInterface;
use App\Infrastructure\Mail\Preferences\NotificationMailSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cancels a mail notification to an account that does not want that kind of mail, or keeps it
 * for the person's daily digest when they chose one for its category (core#333).
 *
 * Laravel stops a notification when a NotificationSending listener returns false, and stops
 * asking further listeners at the first answer that is not null: so this returns null, never
 * true, whenever the mail may go out. Bound scoped, so each request or queued job warns once
 * per notification class without a known category.
 */
final class FilterMailByPreferences
{
    /**
     * @var array<class-string, true>
     */
    private array $warned = [];

    public function __construct(
        private readonly MailCategoryRegistryInterface $categories,
        private readonly MailPreferenceServiceInterface $preferences,
        private readonly MailDigestServiceInterface $digests,
    ) {}

    public function handle(NotificationSending $event): ?false
    {
        // Guests and plain addresses (Notification::route) have no preferences
        if (! in_array($event->channel, ['mail', MailChannel::class], true) || ! $event->notifiable instanceof UserModel) {
            return null;
        }

        // An anonymized account is nobody any more: its address is a placeholder; a bot (core#863) has none to mail
        if ($event->notifiable->anonymized_at !== null || $event->notifiable->isBot()) {
            return false;
        }

        // The digest gathers notices that each went through the person's choices already
        if ($event->notification instanceof IsMailDigest) {
            return null;
        }

        $category = null;
        $level = DB::transactionLevel();

        try {
            $category = $this->categories->forNotification($event->notification);

            if (! $category instanceof MailCategoryDTO) {
                $this->warnOnce($event->notification);

                return null;
            }

            $subject = NotificationMailSubject::of($event->notification);

            if (! $this->preferences->receives($event->notifiable, $category, $subject)) {
                return false;
            }
        } catch (Throwable $exception) {
            // As in MailDeliveryCheck: a caller whose transaction is gone must not go on (core#1085)
            if (DB::transactionLevel() < $level) {
                throw $exception;
            }

            // Mail off by default only goes to whoever asked for it: without an answer, to nobody (core#1071)
            $heldBack = $category instanceof MailCategoryDTO && $category->mailOffByDefault;

            Log::warning($heldBack
                ? 'Could not check the mail preferences; the mail, off by default, is not sent.'
                : 'Could not check the mail preferences; the mail is sent.', [
                    'notification' => $event->notification::class,
                    'user_id' => $event->notifiable->id,
                    'exception' => $exception,
                ]);

            return $heldBack ? false : null;
        }

        // Only what every rule let through may wait for the digest: paused or muted mail is dropped
        return $this->keptForDigest($event, $category, $subject) ? false : null;
    }

    private function keptForDigest(NotificationSending $event, MailCategoryDTO $category, ?MailSubjectDTO $subject): bool
    {
        if ($category->isMandatory() || ! $category->digestible) {
            return false;
        }

        try {
            return $this->digests->holds($event->notifiable, $category, $event->notification, $subject);
        } catch (Throwable $exception) {
            Log::warning('Could not keep a notice for the daily digest; the mail is sent now.', [
                'notification' => $event->notification::class,
                'category' => $category->key,
                'user_id' => $event->notifiable instanceof UserModel ? $event->notifiable->id : null,
                'exception' => $exception,
            ]);

            return false;
        }
    }

    private function warnOnce(object $notification): void
    {
        if (isset($this->warned[$notification::class])) {
            return;
        }

        $this->warned[$notification::class] = true;

        Log::warning('A mail notification without a registered mail category was sent; it cannot be turned off.', [
            'notification' => $notification::class,
            'category' => $notification instanceof HasMailCategory ? $notification->mailCategory() : null,
        ]);
    }
}
