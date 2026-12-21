<?php

declare(strict_types=1);

namespace App\Application\PeriodActivities\DTOs;

use InvalidArgumentException;

/**
 * What an activity cost members of the association and everybody else, in cents (core#1021). 0 is
 * free; null is a price nobody can tell, never free. An activity whose price is not known at all
 * carries no price (`null`) instead of this.
 */
final readonly class ActivityPriceDTO
{
    /**
     * @throws InvalidArgumentException when a price is negative or neither is known
     */
    public function __construct(
        public ?int $memberCents,
        public ?int $nonMemberCents,
    ) {
        if ($memberCents === null && $nonMemberCents === null) {
            throw new InvalidArgumentException('An activity without any known price has no price.');
        }

        if (($memberCents ?? 0) < 0 || ($nonMemberCents ?? 0) < 0) {
            throw new InvalidArgumentException('An activity price is never negative.');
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
