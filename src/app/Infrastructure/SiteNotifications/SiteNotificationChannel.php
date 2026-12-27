<?php

declare(strict_types=1);

namespace App\Infrastructure\SiteNotifications;

use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Realtime\Services\RealtimePublisherInterface;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Application\SiteNotifications\DTOs\SiteNotificationGroupDTO;
use App\Application\SiteNotifications\Services\NamedPeopleCheckInterface;
use App\Application\SiteNotifications\Services\SiteNotificationPreferenceServiceInterface;
use App\Application\SiteNotifications\SiteNotificationIcons;
use App\Application\WebPush\Services\WebPushNotifierInterface;
use App\Domain\SiteNotifications\Repositories\SiteNotificationRepositoryInterface;
use App\Domain\SiteNotifications\ValueObjects\SiteNotice;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Mail\Preferences\NotificationMailSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\NamedPeople;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The «site» notification channel (HasSiteNotification::CHANNEL): stores a notice in the
 * person's notification centre, when its category offers site notices and the person wants it.
 *
 * Everything is decided here, when the notice is delivered (inside the queue worker for a queued
 * notification), so a choice made or an access lost while it waited counts. Bound scoped, so a
 * request or a job warns once per notification class that cannot be shown, and once per class
 * and icon the bell does not draw.
 */
final class SiteNotificationChannel
{
    /**
     * @var array<class-string, true>
     */
    private array $warned = [];

    /**
     * @var array<string, true>
     */
    private array $warnedIcons = [];

    public function __construct(
        private readonly MailCategoryRegistryInterface $categories,
        private readonly SiteNotificationPreferenceServiceInterface $preferences,
        private readonly SiteNotificationRepositoryInterface $notices,
        private readonly RealtimePublisherInterface $realtime,
        private readonly WebPushNotifierInterface $push,
        private readonly NamedPeopleCheckInterface $people,
    ) {}

    /**
     * @return string|null the id of the notice stored, which Laravel hands over as the channel's response
     */
    public function send(object $notifiable, Notification $notification): ?string
    {
        // Only accounts have a notification centre; deactivated and anonymized ones are nobody now
        // A bot (core#863) is not a person either: nothing is stored for it
        if (! $notifiable instanceof UserModel || $notifiable->anonymized_at !== null || $notifiable->trashed() || $notifiable->isBot()) {
            return null;
        }

        $category = $this->categories->forNotification($notification);

        if (! $notification instanceof HasSiteNotification || ! $category instanceof MailCategoryDTO || ! $category->site) {
            $this->warnOnce($notification);

            return null;
        }

        $subject = NotificationMailSubject::of($notification);

        if (! $this->preferences->receives($notifiable, $category, $subject)) {
            return null;
        }

        try {
            $notice = $notification->toSiteNotification($notifiable);
        } catch (Throwable $exception) {
            Log::warning('A site notification could not be built; it is not shown.', [
                'notification' => $notification::class,
                'user_id' => $notifiable->id,
                'exception' => $exception,
            ]);

            return null;
        }

        // The module found the person should not get it (they can no longer see what it is about)
        if (! $notice instanceof SiteNotificationDTO) {
            return null;
        }

        // Nobody is told about what they did themselves
        if ($notice->actorId !== null && $notice->actorId === (string) $notifiable->id) {
            return null;
        }

        $this->warnOnUnknownIcon($notification, $notice);

        $stored = $this->toNotice($notification, $category, $notice, $subject);
        $noticeId = $this->notices->deliver(UserId::fromString($notifiable->id), $stored);

        // It names an account anonymized while it waited (core#1152)
        if ($noticeId === null) {
            return null;
        }

        // It names a guest, or another record of a module, erased while it was being stored (core#1216).
        // Before anything tells the person of it
        if ($this->people->afterStoring($stored->namedPeople)) {
            return null;
        }

        // With real time on, the bell hears of it at once and asks for its counter (core#493)
        $this->realtime->publish(SiteNotificationsRealtimeChannel::for((string) $notifiable->id), SiteNotificationsRealtimeChannel::DELIVERED);

        // And the person's browsers too, when they want this category pushed (core#803). The notice
        // is stored already: a push problem never costs it, nor the mail sent after this channel
        try {
            $this->push->notify((string) $notifiable->id, $noticeId, $category, $subject);
        } catch (Throwable $exception) {
            Log::warning('A site notification could not be pushed; it stays in the bell.', [
                'notification' => $notification::class,
                'user_id' => $notifiable->id,
                'exception' => $exception::class,
            ]);
        }

        return $noticeId;
    }

    private function toNotice(Notification $notification, MailCategoryDTO $category, SiteNotificationDTO $notice, ?MailSubjectDTO $subject): SiteNotice
    {
        return new SiteNotice(
            category: $category->key,
            title: $notice->title,
            url: $notice->url,
            body: $notice->body,
            icon: $notice->icon,
            groupKey: $notice->groupKey,
            actorId: $notice->actorId,
            subjectType: $subject?->type,
            subjectId: $subject?->id,
            groupedTitle: static fn (int $count, int $otherActors): string => $notice->titleFor(
                new SiteNotificationGroupDTO(count: $count, otherActors: $otherActors),
            ),
            private: $notice->private,
            namedPeople: NamedPeople::valid($notice->namedPeople, $notification::class),
        );
    }

    /**
     * An icon the bell does not draw (a typo, or a module newer than this core) is stored as it
     * is and shown with the bell's default icon: a visual slip never costs the notice (core#667).
     */
    private function warnOnUnknownIcon(Notification $notification, SiteNotificationDTO $notice): void
    {
        if ($notice->icon === null || SiteNotificationIcons::isKnown($notice->icon)) {
            return;
        }

        $key = $notification::class.'|'.$notice->icon;

        if (isset($this->warnedIcons[$key])) {
            return;
        }

        $this->warnedIcons[$key] = true;

        Log::warning('A site notification asks for an icon the bell does not draw; it shows the default icon.', [
            'notification' => $notification::class,
            'icon' => $notice->icon,
        ]);
    }

    private function warnOnce(Notification $notification): void
    {
        if (isset($this->warned[$notification::class])) {
            return;
        }

        $this->warned[$notification::class] = true;

        Log::warning('A site notification without a mail category that offers site notices was sent; it is not shown.', [
            'notification' => $notification::class,
            'category' => $notification instanceof HasMailCategory ? $notification->mailCategory() : null,
        ]);
    }
}
