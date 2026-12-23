<?php

declare(strict_types=1);

namespace App\Domain\Authorization\ValueObjects;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * A calendar day the member history is asked about (core#1022), as people read it: a day of the
 * display zone. Whoever holds an instant turns it into that zone first:
 *
 *     MembershipDay::of($timezone->toDisplay($activity->startsAt))
 *
 * Somebody is a member on a day when they are one as that day ends, or now when it is today.
 */
final readonly class MembershipDay
{
    /**
     * @param  string  $value  `Y-m-d`
     */
    private function __construct(public string $value) {}

    /**
     * @throws InvalidArgumentException when it is not a `Y-m-d` day that exists
     */
    public static function fromString(string $value): self
    {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new InvalidArgumentException('A membership day is a calendar day written as Y-m-d.');
        }

        return new self($value);
    }

    /** The day this date shows in the zone it carries: turn an instant into the display zone before */
    public static function of(DateTimeInterface $date): self
    {
        return self::fromString($date->format('Y-m-d'));
    }

    public function previous(): self
    {
        // In UTC, where every day has 24 hours
        return self::of((new DateTimeImmutable($this->value, new DateTimeZone('UTC')))->modify('-1 day'));
    }

    public function isAfter(self $other): bool
    {
        return $this->value > $other->value;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
