<?php

declare(strict_types=1);

namespace App\Application\PeriodActivities\DTOs;

use App\Domain\PeriodActivities\Exceptions\InvalidPeriodActivityException;
use App\Domain\PeriodActivities\PeriodActivityRule;

/**
 * What an activity cost members of the association and everybody else, in cents (core#1021). 0 is
 * free; null is a price nobody can tell, never free. An activity whose price is not known at all
 * carries no price (`null`) instead of this.
 */
final readonly class ActivityPriceDTO
{
    /**
     * @throws InvalidPeriodActivityException when a price is negative or neither is known
     */
    public function __construct(
        public ?int $memberCents,
        public ?int $nonMemberCents,
    ) {
        if ($memberCents === null && $nonMemberCents === null) {
            throw InvalidPeriodActivityException::breaking(PeriodActivityRule::NoKnownPrice);
        }

        if (($memberCents ?? 0) < 0 || ($nonMemberCents ?? 0) < 0) {
            throw InvalidPeriodActivityException::breaking(PeriodActivityRule::NegativePrice);
        }
    }

    public static function free(): self
    {
        return new self(0, 0);
    }

    /** Known to be free for everybody; false also when one of the prices is unknown */
    public function isFree(): bool
    {
        return $this->memberCents === 0 && $this->nonMemberCents === 0;
    }
}
