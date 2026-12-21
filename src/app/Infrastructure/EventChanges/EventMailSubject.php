<?php

declare(strict_types=1);

namespace App\Infrastructure\EventChanges;

use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;

/**
 * An event as a mail subject (core#1027): what the footer of its change notices mutes, named in
 * the person's muted list by the event's title. The same type the site news give an event
 * (`SiteNewsKind::subjectType()`): both are about the same thing.
 */
final class EventMailSubject
{
    public const string TYPE = 'core.event';

    public function of(string $eventId): MailSubjectDTO
    {
        $title = EventModel::query()->whereKey($eventId)->value('title');

        return new MailSubjectDTO(
            self::TYPE,
            $eventId,
            is_string($title) && trim($title) !== '' ? $title : (string) __('event_changes.subject_type'),
            'event_changes.subject_type',
        );
    }
}
