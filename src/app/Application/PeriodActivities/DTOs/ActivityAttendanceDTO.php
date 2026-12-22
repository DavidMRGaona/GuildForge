<?php

declare(strict_types=1);

namespace App\Application\PeriodActivities\DTOs;

use App\Domain\PeriodActivities\AttendanceBasis;

/**
 * Who attended an activity and how they were counted (core#1021). Without knowing who attended there
 * are no people at all (`null`), so an unknown attendance can never be read as nobody: a known 0 is
 * an ActivityPeopleDTO without anybody.
 */
final readonly class ActivityAttendanceDTO
{
    private function __construct(
        public AttendanceBasis $basis,
        public ?ActivityPeopleDTO $people,
    ) {}

    /** Who came: a check-in, or the players without the no-shows */
    public static function actual(ActivityPeopleDTO $people): self
    {
        return new self(AttendanceBasis::Actual, $people);
    }

    /** Who had a confirmed place, when nobody noted who came */
    public static function confirmedRegistrations(ActivityPeopleDTO $people): self
    {
        return new self(AttendanceBasis::ConfirmedRegistrations, $people);
    }

    public static function unknown(): self
    {
        return new self(AttendanceBasis::Unknown, null);
    }

    /**
     * @phpstan-assert-if-true !null $this->people
     */
    public function isKnown(): bool
    {
        return $this->people instanceof ActivityPeopleDTO;
    }

    /** The same way of counting with other people; an unknown attendance stays unknown */
    public function withPeople(ActivityPeopleDTO $people): self
    {
        return $this->isKnown() ? new self($this->basis, $people) : $this;
    }
}
