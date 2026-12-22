<?php

declare(strict_types=1);

namespace App\Application\Authorization\DTOs;

use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use App\Domain\Authorization\Enums\MemberHistoryGap;
use App\Domain\Authorization\ValueObjects\MembershipDay;
use InvalidArgumentException;

/**
 * The association members at the start of a period, the ones who joined and left during it and the
 * ones at its close (core#1022). Each person counts once at most in each figure, and they always add
 * up: opening + joined − left = closing.
 *
 * - opening, joined and left are known together or not at all; the closing may be known alone.
 * - A figure that is not known is null, never a 0, and `gap` says why.
 */
final readonly class MemberMovementDTO
{
    /**
     * @param  int|null  $opening  members the day before the period
     * @param  int|null  $joined  not members at the start, and members some day of the period
     * @param  int|null  $left  members at the start or some day of the period, and not at its close
     * @param  int|null  $closing  members on closingDay
     * @param  MembersByAgeDTO|null  $closingByAge  only from a register and when bands were asked for
     * @param  MembershipDay|null  $closingDay  the last day of the period, or today while it has not ended
     * @param  bool  $approximate  whether any of the figures may differ from what really was
     */
    private function __construct(
        public ?int $opening,
        public ?int $joined,
        public ?int $left,
        public ?int $closing,
        public ?MembersByAgeDTO $closingByAge,
        public ?MembershipDay $closingDay,
        public ?AssociationMemberCountSource $source,
        public bool $approximate,
        public ?MemberHistoryGap $gap,
    ) {}

    /**
     * @throws InvalidArgumentException when a figure is negative or they do not add up
     */
    public static function known(
        int $opening,
        int $joined,
        int $left,
        int $closing,
        MembershipDay $closingDay,
        AssociationMemberCountSource $source,
        bool $approximate,
        ?MembersByAgeDTO $closingByAge = null,
    ): self {
        if (min($opening, $joined, $left, $closing) < 0 || $opening + $joined - $left !== $closing) {
            throw new InvalidArgumentException('A member movement has no negative figure and always adds up.');
        }

        return new self($opening, $joined, $left, $closing, $closingByAge, $closingDay, $source, $approximate, null);
    }

    /**
     * @throws InvalidArgumentException when the figure is negative
     */
    public static function closingOnly(
        int $closing,
        MembershipDay $closingDay,
        AssociationMemberCountSource $source,
        bool $approximate,
        MemberHistoryGap $gap,
        ?MembersByAgeDTO $closingByAge = null,
    ): self {
        if ($closing < 0) {
            throw new InvalidArgumentException('An association member count cannot be negative.');
        }

        return new self(null, null, null, $closing, $closingByAge, $closingDay, $source, $approximate, $gap);
    }

    public static function unknown(MemberHistoryGap $gap, ?AssociationMemberCountSource $source = null): self
    {
        return new self(null, null, null, null, null, null, $source, false, $gap);
    }

    /**
     * @phpstan-assert-if-true int $this->opening
     * @phpstan-assert-if-true int $this->joined
     * @phpstan-assert-if-true int $this->left
     * @phpstan-assert-if-true int $this->closing
     * @phpstan-assert-if-true MembershipDay $this->closingDay
     */
    public function isMovementKnown(): bool
    {
        return $this->opening !== null;
    }

    /**
     * @phpstan-assert-if-true int $this->closing
     * @phpstan-assert-if-true MembershipDay $this->closingDay
     * @phpstan-assert-if-true AssociationMemberCountSource $this->source
     */
    public function isClosingKnown(): bool
    {
        return $this->closing !== null;
    }
}
