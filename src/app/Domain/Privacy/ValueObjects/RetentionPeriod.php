<?php

declare(strict_types=1);

namespace App\Domain\Privacy\ValueObjects;

use App\Domain\Privacy\Enums\RetentionUnit;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * A retention period in force: an amount of days or calendar years. `before()` gives the moment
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
        return $moment->modify('-'.$this->modifier());
    }

    public function after(DateTimeImmutable $moment): DateTimeImmutable
    {
        return $moment->modify('+'.$this->modifier());
    }

    public function equals(self $other): bool
    {
        return $this->amount === $other->amount && $this->unit === $other->unit;
    }

    private function modifier(): string
    {
        return $this->amount.' '.($this->unit === RetentionUnit::Years ? 'years' : 'days');
    }
}
