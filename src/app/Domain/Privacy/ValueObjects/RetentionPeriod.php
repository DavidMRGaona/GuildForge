<?php

declare(strict_types=1);

namespace App\Domain\Privacy\ValueObjects;

use App\Domain\Privacy\Enums\RetentionUnit;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * A retention period in force: an amount of days or calendar years (never spilling over the end of
 * a month). `before()` gives the moment
 * the period started counting back from another one (what ended before it is past the period);
 * `after()` the moment the period ends when it starts at the one given.
 */
final readonly class RetentionPeriod
{
    public function __construct(
        public int $amount,
        public RetentionUnit $unit,
    ) {
        if ($amount < 1) {
            throw new InvalidArgumentException('A retention period lasts at least one day or year.');
        }
    }

    public function before(DateTimeImmutable $moment): DateTimeImmutable
    {
        return $this->shift($moment, -1);
    }

    public function after(DateTimeImmutable $moment): DateTimeImmutable
    {
        return $this->shift($moment, 1);
    }

    public function equals(self $other): bool
    {
        return $this->amount === $other->amount && $this->unit === $other->unit;
    }

    /**
     * Years never spill into the next month: from the 29th of February they land on the 28th
     * in a common year, never on the 1st of March, which would erase a day early.
     */
    private function shift(DateTimeImmutable $moment, int $direction): DateTimeImmutable
    {
        $sign = $direction < 0 ? '-' : '+';

        if ($this->unit === RetentionUnit::Days) {
            return $moment->modify($sign.$this->amount.' days');
        }

        $shifted = $moment->modify($sign.$this->amount.' years');

        return $shifted->format('d') === $moment->format('d')
            ? $shifted
            : $shifted->modify('last day of previous month');
    }
}
