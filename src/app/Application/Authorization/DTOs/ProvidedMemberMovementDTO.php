<?php

declare(strict_types=1);

namespace App\Application\Authorization\DTOs;

use App\Domain\Authorization\ValueObjects\AgeBands;

/**
 * What the module keeping the members register answers about a period (core#1022): figures only,
 * members without an account included. See MemberMovementDTO for what each one means.
 *
 * What the register cannot tell is null: opening, joined and left together (the period starts before
 * its records do), or everything (unknown()). It never throws: the reader checks it with brokenRule().
 */
final readonly class ProvidedMemberMovementDTO
{
    /**
     * @param  MembersByAgeDTO|null  $closingByAge  with the very bands it was given, whenever they were
     * @param  bool  $approximate  whether the register can only tell some of these figures roughly
     */
    public function __construct(
        public ?int $opening,
        public ?int $joined,
        public ?int $left,
        public ?int $closing,
        public ?MembersByAgeDTO $closingByAge = null,
        public bool $approximate = false,
    ) {}

    /** The register does not reach back to the period */
    public static function unknown(): self
    {
        return new self(null, null, null, null);
    }

    /**
     * @param  AgeBands|null  $bands  the ones it was asked for
     * @return string|null the rule it breaks (snake_case), null when it is right
     */
    public function brokenRule(?AgeBands $bands): ?string
    {
        $movement = [$this->opening, $this->joined, $this->left];
        $known = array_filter([...$movement, $this->closing], static fn (?int $figure): bool => $figure !== null);

        if (array_any($known, static fn (int $figure): bool => $figure < 0)) {
            return 'negative_figure';
        }

        $missing = count(array_filter($movement, static fn (?int $figure): bool => $figure === null));

        if (($missing !== 0 && $missing !== 3) || ($missing === 0 && $this->closing === null)) {
            return 'partial_movement';
        }

        if ($missing === 0 && $this->opening + $this->joined - $this->left !== $this->closing) {
            return 'does_not_add_up';
        }

        return $bands instanceof AgeBands && $this->closing !== null ? $this->brokenAgeRule($bands, $this->closing) : null;
    }

    private function brokenAgeRule(AgeBands $bands, int $closing): ?string
    {
        if (! $this->closingByAge instanceof MembersByAgeDTO) {
            return 'age_bands_missing';
        }

        // Counted with $counts[$band]++, the bands come in the order they were met: right total, wrong bands
        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType (what a provider breaking the contract could answer)
        if (! array_is_list($this->closingByAge->counts) || ! array_all($this->closingByAge->counts, static fn (mixed $count): bool => is_int($count))) {
            return 'age_bands_not_a_list';
        }

        if (min(0, $this->closingByAge->withoutBirthDate, ...$this->closingByAge->counts) < 0) {
            return 'negative_figure';
        }

        return $this->closingByAge->bands->equals($bands)
            && count($this->closingByAge->counts) === count($bands->starts)
            && $this->closingByAge->total() === $closing
                ? null
                : 'age_bands_do_not_add_up';
    }
}
