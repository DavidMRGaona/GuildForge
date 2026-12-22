<?php

declare(strict_types=1);

namespace App\Application\PeriodActivities\DTOs;

use App\Domain\Activity\ActivityIdentifierRule;
use App\Domain\PeriodActivities\Exceptions\InvalidPeriodActivityException;
use App\Domain\PeriodActivities\PeriodActivityAccess;
use App\Domain\PeriodActivities\PeriodActivityKind;
use App\Domain\PeriodActivities\PeriodActivityRule;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * One activity the association held (core#1021): what it was, when and where, and how many people
 * took part. What the source does not know is null, never a guess: an unknown attendance, volunteers
 * nobody records, a price the module does not keep. It never carries a person's name.
 *
 * `$startsAt` and `$endsAt` are instants kept in the storage zone (PHP's default zone, which the
 * application sets to it), so storing them through query bindings never shifts them.
 */
final readonly class PeriodActivityDTO
{
    /** Stable, unique within its source; a UUID is kept in lower case */
    public string $id;

    public string $title;

    public DateTimeImmutable $startsAt;

    /** Null when it cannot be told, never the start instead */
    public ?DateTimeImmutable $endsAt;

    public ?string $place;

    /** The event it belongs to: a table or a tournament held in it. Always null for an event */
    public ?string $eventId;

    /**
     * @param  ActivityPeopleDTO|null  $volunteers  who organized or ran it, also when their name is
     *                                              shown nowhere (only totals are ever shown); null
     *                                              when the source does not know, never an empty one
     * @param  string|null  $eventId  UUID of an event
     *
     * @throws InvalidPeriodActivityException when it breaks the contract; locate() adds which one it is
     */
    public function __construct(
        string $id,
        public PeriodActivityKind $kind,
        string $title,
        DateTimeImmutable $startsAt,
        ?DateTimeImmutable $endsAt,
        public ActivityAttendanceDTO $attendance,
        public ?ActivityPeopleDTO $volunteers,
        ?string $place = null,
        ?string $eventId = null,
        public ?ActivityCampaignDTO $campaign = null,
        public ?ActivityGameSystemDTO $gameSystem = null,
        public ?ActivityPriceDTO $price = null,
        public ?PeriodActivityAccess $access = null,
    ) {
        $this->id = ActivityIdentifierRule::stableId($id) ?? throw InvalidPeriodActivityException::breaking(PeriodActivityRule::UnstableId);
        $this->title = trim($title);
        $place = trim((string) $place);
        $this->place = $place === '' ? null : $place;

        if ($this->title === '') {
            throw InvalidPeriodActivityException::breaking(PeriodActivityRule::BlankTitle);
        }

        if ($endsAt instanceof DateTimeImmutable && $endsAt < $startsAt) {
            throw InvalidPeriodActivityException::breaking(PeriodActivityRule::EndsBeforeStart);
        }

        $storageZone = new DateTimeZone(date_default_timezone_get());
        $this->startsAt = $startsAt->setTimezone($storageZone);
        $this->endsAt = $endsAt?->setTimezone($storageZone);

        if ($eventId !== null) {
            if ($kind === PeriodActivityKind::Event) {
                throw InvalidPeriodActivityException::breaking(PeriodActivityRule::EventInsideEvent);
            }

            // Accounts and events share the same id: a UUID in lower case
            $eventId = ActivityIdentifierRule::userId($eventId) ?? throw InvalidPeriodActivityException::breaking(PeriodActivityRule::InvalidEventId);
        }

        $this->eventId = $eventId;
    }

    /**
     * Builds an activity and, when anything fails on the way (a rule of this contract, a relation
     * that is not there), says which one it was. A price or its people are built before it and do not
     * know: a source wraps the whole building of each row.
     *
     * @param  Closure(): self  $build
     *
     * @throws InvalidPeriodActivityException
     */
    public static function locate(string $id, Closure $build): self
    {
        try {
            return $build();
        } catch (Throwable $exception) {
            throw InvalidPeriodActivityException::in($id, $exception);
        }
    }

    /** The same activity with its people counted again */
    public function withPeople(ActivityAttendanceDTO $attendance, ?ActivityPeopleDTO $volunteers): self
    {
        return new self(
            $this->id,
            $this->kind,
            $this->title,
            $this->startsAt,
            $this->endsAt,
            $attendance,
            $volunteers,
            $this->place,
            $this->eventId,
            $this->campaign,
            $this->gameSystem,
            $this->price,
            $this->access,
        );
    }
}
