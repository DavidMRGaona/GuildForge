<?php

declare(strict_types=1);

namespace App\Application\Authorization\DTOs;

use App\Domain\Authorization\ValueObjects\AgeBands;

/**
 * The members at the close of a period split into the age bands asked for (core#1022), by their
 * age that day. Counts only: a date of birth never leaves the members register.
 */
final readonly class MembersByAgeDTO
{
    /**
     * @param  list<int>  $counts  one per band, in the order of the bands
     * @param  int  $withoutBirthDate  members whose age is not known («sin datos»)
     */
    public function __construct(
        public AgeBands $bands,
        public array $counts,
        public int $withoutBirthDate,
    ) {}

    public function total(): int
    {
        return array_sum($this->counts) + $this->withoutBirthDate;
    }

    /**
     * @return list<array{from: int, to: int|null, count: int}> each band with its count, to draw it
     */
    public function rows(): array
    {
        return array_map(
            static fn (array $range, int $count): array => [...$range, 'count' => $count],
            $this->bands->ranges(),
            $this->counts,
        );
    }
}
