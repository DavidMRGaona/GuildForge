<?php

declare(strict_types=1);

namespace App\Infrastructure\PeriodActivities\Sources;

use App\Application\PeriodActivities\Contracts\PeriodActivitySourceInterface;
use App\Application\PeriodActivities\DTOs\ActivityAttendanceDTO;
use App\Application\PeriodActivities\DTOs\ActivityPriceDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\PeriodActivities\PeriodActivityAccess;
use App\Domain\PeriodActivities\PeriodActivityKind;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;

/**
 * The site's published events (core#1021). A published event is a public page, so its access is open.
 *
 * Who attended is unknown here on purpose: people take part through modules, and whoever writes a
 * report asks EventParticipantsInterface (core#1004) for each event, which joins them without
 * repeating anybody and whose totalCount() does not go down when somebody leaves the site
 * (core#1173). Answering it here too would ask every module once per event, and an event that
 * could not be read would look like one nobody counted. The volunteers are unknown too, since an event
 * does not record who organizes it.
 */
final readonly class EventPeriodActivitySource implements PeriodActivitySourceInterface
{
    public const string TYPE = 'core.event';

    public function __construct(
        private TimezoneServiceInterface $timezone,
    ) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function label(): string
    {
        return __('period_activities.event.label');
    }

    public function activities(ActivityPeriod $period): array
    {
        $events = EventModel::query()
            ->where('is_published', true)
            ->where('start_date', '>=', $this->timezone->toStorage($period->start))
            ->where('start_date', '<', $this->timezone->toStorage($period->end))
            ->orderedByStart()
            ->get(['id', 'title', 'start_date', 'end_date', 'location', 'member_price', 'non_member_price']);

        return array_values($events->map(static fn (EventModel $event): PeriodActivityDTO => PeriodActivityDTO::locate(
            (string) $event->id,
            static fn (): PeriodActivityDTO => self::activity($event),
        ))->all());
    }

    private static function activity(EventModel $event): PeriodActivityDTO
    {
        $startsAt = $event->start_date->toDateTimeImmutable();
        $endsAt = $event->end_date->toDateTimeImmutable();

        return new PeriodActivityDTO(
            id: (string) $event->id,
            kind: PeriodActivityKind::Event,
            title: $event->title,
            startsAt: $startsAt,
            // Stored without an offset, 02:30 to 02:15 of the hour lived twice in October reads
            // backwards: its end is not known, and it never costs the other events
            endsAt: $endsAt < $startsAt ? null : $endsAt,
            attendance: ActivityAttendanceDTO::unknown(),
            volunteers: null,
            place: $event->location,
            price: self::price($event->member_price, $event->non_member_price),
            access: PeriodActivityAccess::Open,
        );
    }

    /**
     * Without any price an event is free, as its page and Event::isFree() say. With a price only for
     * the rest, members pay nothing; with one only for members, nobody says what the rest pay.
     */
    private static function price(?string $member, ?string $nonMember): ActivityPriceDTO
    {
        return match (true) {
            $member === null && $nonMember === null => ActivityPriceDTO::free(),
            $member === null => new ActivityPriceDTO(0, self::cents($nonMember)),
            default => new ActivityPriceDTO(self::cents($member), $nonMember === null ? null : self::cents($nonMember)),
        };
    }

    /** From the decimal the column keeps (`19.99`) */
    private static function cents(string $price): int
    {
        return (int) round(((float) $price) * 100);
    }
}
