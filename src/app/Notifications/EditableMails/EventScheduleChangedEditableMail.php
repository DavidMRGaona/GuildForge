<?php

declare(strict_types=1);

namespace App\Notifications\EditableMails;

use App\Application\Mail\Content\Contracts\EditableMailInterface;
use App\Application\Mail\Content\DTOs\EditableMailSlotsDTO;
use App\Application\Mail\Content\DTOs\MailPlaceholderDTO;
use App\Domain\EventChanges\EventSchedule;
use App\Domain\Mail\Content\MailButton;
use App\Domain\Mail\Content\MailContentDocument;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\EventScheduleChangedNotification;
use DateTimeImmutable;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * The notice about a changed event as an editable mail (core#1027): the association may change its
 * subject, its general line and its button, and add buttons of its own. The lines saying what
 * changed carry data and always stay.
 */
final readonly class EventScheduleChangedEditableMail implements EditableMailInterface
{
    public const string KEY = 'core.event-schedule-changed';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('event_changes.editable.label');
    }

    public function description(): string
    {
        return __('event_changes.editable.description');
    }

    public function placeholders(): array
    {
        return [
            new MailPlaceholderDTO('event', __('event_changes.editable.placeholders.event')),
            new MailPlaceholderDTO('event_url', __('event_changes.editable.placeholders.event_url'), isLink: true),
        ];
    }

    public function slots(): EditableMailSlotsDTO
    {
        return new EditableMailSlotsDTO(subject: true, body: true, signOff: false, mainButton: true, extraButtons: true);
    }

    public function defaultSubject(): string
    {
        return __('event_changes.subject', ['title' => '{{event}}']);
    }

    public function defaultBody(): string
    {
        return '<p>'.e(__('event_changes.intro')).'</p>';
    }

    public function defaultSignOff(): string
    {
        return '';
    }

    public function defaultMainButton(): MailButton
    {
        return new MailButton(__('event_changes.open'), '{{event_url}}');
    }

    public function variants(): array
    {
        return [];
    }

    public function preview(?MailContentDocument $document, ?string $variant): MailMessage
    {
        $start = new DateTimeImmutable('next saturday 18:00');
        $sample = (new EventModel)->forceFill([
            'id' => '00000000-0000-7000-8000-000000000000',
            'title' => __('event_changes.editable.sample_title'),
            'slug' => 'evento-de-ejemplo',
            'is_published' => true,
            'start_date' => $start->modify('+1 week'),
            'end_date' => $start->modify('+1 week 4 hours'),
        ]);
        $before = new EventSchedule($start, $start->modify('+4 hours'), __('event_changes.editable.sample_before'));
        $after = new EventSchedule($start->modify('+1 week'), $start->modify('+1 week 4 hours'), __('event_changes.editable.sample_after'));

        return EventScheduleChangedNotification::preview($sample, $before, $after, $document)->toMail(new UserModel);
    }
}
