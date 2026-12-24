<?php

declare(strict_types=1);

namespace App\Domain\Authorization\ValueObjects;

use InvalidArgumentException;

/**
 * The days the member movement is asked for (core#1022), the first and the last included. The
 * members at its start are the ones of the day before it, and the members at its close the ones
 * of its last day, so the close of a year is the start of the next.
 */
final readonly class MembershipPeriod
{
    /**
     * @throws InvalidArgumentException when it ends before it starts
     */
    public function __construct(
        public MembershipDay $firstDay,
        public MembershipDay $lastDay,
    ) {
        if ($firstDay->isAfter($lastDay)) {
            throw new InvalidArgumentException('A membership period never ends before it starts.');
        }
    }

    /** The day whose members are the ones at the start of the period */
    public function dayBefore(): MembershipDay
    {
        return $this->firstDay->previous();
    }

    /**
     * The same period, ending on this day when it goes past it.
     *
     * @throws InvalidArgumentException when it starts after that day
     */
    public function cutAt(MembershipDay $day): self
    {
        return $this->lastDay->isAfter($day) ? new self($this->firstDay, $day) : $this;
    }
}
