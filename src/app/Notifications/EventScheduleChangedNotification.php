<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Mail\Content\DTOs\ResolvedMailContentDTO;
use App\Application\Mail\Content\Services\EditableMailContentInterface;
use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\Mail\Contracts\HasMailSubject;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\Services\TimezoneServiceInterface;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Domain\EventChanges\EventSchedule;
use App\Domain\EventChanges\EventScheduleField;
use App\Domain\Mail\Content\MailContentDocument;
use App\Infrastructure\EventChanges\EventMailSubject;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\EditableMails\EventScheduleChangedEditableMail;
use App\Notifications\Support\EditableMailMessage;
use App\Notifications\Support\LiteralMailLine;
use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells whoever goes to an event that its date, time or place changed (core#1027): what it was and
 * what it is now, in the display zone, by mail and in the bell. The event is read again when it is
 * delivered: once it is gone, unpublished or over, nobody needs it. Editable from the panel
 * (EventScheduleChangedEditableMail): the lines with the changes always stay.
 */
final class EventScheduleChangedNotification extends Notification implements HasMailCategory, HasMailSubject, HasSiteNotification, ShouldQueue
{
    use Queueable;

    /** The panel's preview: this unsaved content (null: the original text) and a sample event */
    private bool $previewing = false;

    private ?MailContentDocument $previewDocument = null;

    private ?EventModel $event = null;

    public function __construct(
        public readonly string $eventId,
        public readonly EventSchedule $before,
        public readonly EventSchedule $after,
    ) {
        $this->afterCommit();
    }

    public static function preview(EventModel $sample, EventSchedule $before, EventSchedule $after, ?MailContentDocument $document): self
    {
        $notification = new self((string) $sample->id, $before, $after);
        $notification->previewing = true;
        $notification->previewDocument = $document;
        $notification->event = $sample;

        return $notification;
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', HasSiteNotification::CHANNEL];
    }

    /**
     * Applies to the mail and to the bell alike.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        if (! $notifiable instanceof UserModel || app(ImpersonationContextInterface::class)->isActive()) {
            return false;
        }

        $event = $this->event();

        return $event instanceof EventModel && $event->is_published && $event->end_date->isFuture();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $title = $this->title();
        $url = url($this->path());
        $content = $this->content(['event' => $title, 'event_url' => $url]);

        $mail = EditableMailMessage::subject(new MailMessage, $content, __('event_changes.subject', ['title' => $title]));
        EditableMailMessage::body($mail, $content, static fn (MailMessage $mail): MailMessage => $mail->line(__('event_changes.intro')));
        $mail->line(LiteralMailLine::labelled(__('event_changes.event'), $title));
        foreach ($this->changeLines() as [$label, $before, $after, $written]) {
            $mail->line($written
                ? LiteralMailLine::of(static fn (Closure $literal): string => '**'.$label.':** '.__('event_changes.change', ['before' => $literal($before), 'after' => $literal($after)]))
                : '**'.$label.':** '.__('event_changes.change', ['before' => $before, 'after' => $after]));
        }
        EditableMailMessage::action($mail, $content, __('event_changes.open'), $url);

        return EditableMailMessage::extraButtons($mail, $content);
    }

    public function toSiteNotification(object $notifiable): SiteNotificationDTO
    {
        $lines = array_map(
            static fn (array $line): string => $line[0].': '.__('event_changes.change', ['before' => $line[1], 'after' => $line[2]]),
            $this->changeLines(),
        );

        return new SiteNotificationDTO(
            title: __('event_changes.subject', ['title' => $this->title()]),
            url: $this->path(),
            body: implode(' · ', $lines),
            icon: 'calendar-days',
            groupKey: EventMailSubject::TYPE.':'.$this->eventId,
        );
    }

    public function mailCategory(): string
    {
        return CoreMailCategories::EVENT_CHANGES;
    }

    public function mailSubject(): MailSubjectDTO
    {
        return app(EventMailSubject::class)->of($this->eventId);
    }

    /**
     * One line per thing that changed: when (start and end together) and where.
     *
     * @return list<array{string, string, string, bool}> label, before, after, and whether people wrote the values
     */
    private function changeLines(): array
    {
        $changes = $this->after->changesFrom($this->before);
        $lines = [];

        if (in_array(EventScheduleField::Start, $changes, true) || in_array(EventScheduleField::End, $changes, true)) {
            $lines[] = [__('event_changes.when'), $this->when($this->before), $this->when($this->after), false];
        }

        if (in_array(EventScheduleField::Location, $changes, true)) {
            $lines[] = [__('event_changes.where'), $this->before->location ?? __('event_changes.no_location'), $this->after->location ?? __('event_changes.no_location'), true];
        }

        return $lines;
    }

    /** «09/01/2027 18:00 – 22:00», or both dates when it ends another day, in the display zone */
    private function when(EventSchedule $schedule): string
    {
        $timezone = app(TimezoneServiceInterface::class);
        $sameDay = $timezone->format($schedule->start, 'Y-m-d') === $timezone->format($schedule->end, 'Y-m-d');

        return $timezone->format($schedule->start).' – '.$timezone->format($schedule->end, $sameDay ? 'H:i' : 'd/m/Y H:i');
    }

    /**
     * @param  array<string, string|null>  $values
     */
    private function content(array $values): ResolvedMailContentDTO
    {
        $editable = app(EditableMailContentInterface::class);

        if (! $this->previewing) {
            return $editable->for(EventScheduleChangedEditableMail::KEY, $values);
        }

        return $this->previewDocument instanceof MailContentDocument
            ? $editable->resolve(EventScheduleChangedEditableMail::KEY, $this->previewDocument, $values)
            : ResolvedMailContentDTO::original();
    }

    private function title(): string
    {
        return trim((string) $this->event()?->title);
    }

    private function path(): string
    {
        return '/eventos/'.$this->event()?->slug;
    }

    private function event(): ?EventModel
    {
        return $this->event ??= EventModel::query()->find($this->eventId);
    }
}
