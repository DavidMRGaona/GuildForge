<?php

declare(strict_types=1);

namespace App\Domain\Authorization\ValueObjects;

use InvalidArgumentException;

/**
 * The age bands whoever asks wants the members split into (core#1022), given by the age each one
 * starts at: `startingAt(0, 14, 31)` is 0 to 13, 14 to 30, and 31 or more. Given so, they cover
 * every age with no gap and no overlap, and the bands plus the members without a date of birth
 * always add up to all of them.
 *
 * A date of birth never leaves the members register: it calls indexOf() and answers counts only.
 */
final readonly class AgeBands
{
    /** At most: many narrow bands would tell the members' ages one by one */
    public const int MAX_BANDS = 10;

    /** Nobody is older: a date of birth further back is a mistake, so it counts as none */
    private const int MAX_AGE = 130;

    /**
     * @param  non-empty-list<int>  $starts
     */
    private function __construct(public array $starts) {}

    /**
     * @throws InvalidArgumentException when the first is not 0, they do not go up or there are too many
     */
    public static function startingAt(int ...$starts): self
    {
        $starts = array_values($starts);

        if ($starts === [] || $starts[0] !== 0) {
            throw new InvalidArgumentException('The first age band starts at 0, so no member is left out of them.');
        }

        if (count($starts) > self::MAX_BANDS) {
            throw new InvalidArgumentException(sprintf('There are %d age bands at most.', self::MAX_BANDS));
        }

        foreach ($starts as $index => $start) {
            if ($start > self::MAX_AGE || ($index > 0 && $start <= $starts[$index - 1])) {
                throw new InvalidArgumentException('Each age band starts at a higher age than the one before.');
            }
        }

        return new self($starts);
    }

    /**
     * @return non-empty-list<array{from: int, to: int|null}> the last one has no end
     */
    public function ranges(): array
    {
        return array_map(
            fn (int $index, int $start): array => [
                'from' => $start,
                'to' => isset($this->starts[$index + 1]) ? $this->starts[$index + 1] - 1 : null,
            ],
            array_keys($this->starts),
            $this->starts,
        );
    }

    /**
     * The band of somebody born on a day, by their age on another: null without a date of birth, or
     * with one that cannot be right (later than that day, or too far back). Whoever was born on 29
     * February turns a year older on 1 March when the year has no such day.
     */
    public function indexOf(?MembershipDay $bornOn, MembershipDay $on): ?int
    {
        if (! $bornOn instanceof MembershipDay || $bornOn->isAfter($on)) {
            return null;
        }

        $age = (int) substr($on->value, 0, 4) - (int) substr($bornOn->value, 0, 4)
            - (substr($on->value, 5) < substr($bornOn->value, 5) ? 1 : 0);

        if ($age > self::MAX_AGE) {
            return null;
        }

        $band = 0;
        foreach ($this->starts as $index => $start) {
            if ($age >= $start) {
                $band = $index;
            }
        }

        return $band;
    }

    public function equals(self $other): bool
    {
        return $this->starts === $other->starts;
    }
}
