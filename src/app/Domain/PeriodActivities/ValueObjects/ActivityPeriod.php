<?php

declare(strict_types=1);

namespace App\Domain\PeriodActivities\ValueObjects;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * The period activities are asked for (core#1021): from an instant, included, up to another, left
 * out, so consecutive periods share no activity and miss none. «2026» is midnight of 1 January 2026
 * to midnight of 1 January 2027 in the display zone; whoever asks turns those wall times into
 * instants with TimezoneServiceInterface::fromDisplayWallTime().
 *
 * Both ends are kept in the storage zone (PHP's default zone, which the application sets to it), so
 * they can be bound to a query as they are, and in whole seconds, as the columns keep them.
 */
final readonly class ActivityPeriod
{
    public DateTimeImmutable $start;

    public DateTimeImmutable $end;

    /**
     * @throws InvalidArgumentException when it does not end after it starts
     */
    public function __construct(DateTimeImmutable $start, DateTimeImmutable $end)
    {
        $this->start = $this->stored($start);
        $this->end = $this->stored($end);

        if ($this->end <= $this->start) {
            throw new InvalidArgumentException('An activity period ends after it starts.');
        }
    }

    public function contains(DateTimeInterface $instant): bool
    {
        return $instant >= $this->start && $instant < $this->end;
    }

    private function stored(DateTimeImmutable $instant): DateTimeImmutable
    {
        return $instant->setTimestamp($instant->getTimestamp())->setTimezone(new DateTimeZone(date_default_timezone_get()));
    }
}
