<?php

declare(strict_types=1);

namespace App\Application\Calendar\DTOs;

use App\Domain\Calendar\Enums\CalendarSourceColor;
use DateTimeImmutable;

final readonly class CalendarEntryDTO
{
    /**
     * `$details` is merged verbatim into the calendar JSON. The public detail
     * panel renders these keys generically, so any source may fill them:
     * `description`, `location`, `imagePublicId`, `tags` and `meta`, a list
     * of `['icon' => string, 'label' => string, 'value' => string]` rows
     * (label and value already translated) shown under the date and place.
     * Icons known by the core: dice, user, users, monitor, clock, map-pin.
     *
     * `$sequence` and `$lastModified` reach the calendar feeds as SEQUENCE and LAST-MODIFIED
     * (core#1027): a source that counts the changes of an entry's date, time or place gives the
     * count, so clients that look at it take the entry as updated. Null leaves them out.
     *
     * `$parent` points at the entry this one hangs from (a game session of an
     * event: `('event', $eventId)`). The calendar draws it inside its parent
     * when both are shown, and names the parent otherwise, only when the public
     * calendar shows it. One level only: a parent that hangs from another
     * entry, or an entry that points at itself, is drawn on its own.
     *
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public string $id,
        public string $sourceType,
        public string $sourceLabel,
        public CalendarSourceColor $color,
        public string $title,
        public DateTimeImmutable $start,
        public ?DateTimeImmutable $end,
        public string $url,
        public array $details = [],
        public ?int $sequence = null,
        public ?DateTimeImmutable $lastModified = null,
        public ?CalendarEntryReferenceDTO $parent = null,
    ) {}
}
