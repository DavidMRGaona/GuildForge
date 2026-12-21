<?php

declare(strict_types=1);

namespace App\Application\Association\Fees\DTOs;

use App\Application\Association\Fees\Enums\FeeScheduleOutcome;

/**
 * The fees in force, as the reader found them (core#1018). Only a Read result is an answer: an
 * Unavailable one has no fees and must never be shown or taken as "no fees".
 */
final readonly class FeeScheduleResultDTO
{
    /**
     * @param  list<CurrentFeeDTO>  $fees  in the provider's order
     */
    private function __construct(
        public FeeScheduleOutcome $outcome,
        public array $fees,
    ) {}

    /**
     * @param  list<CurrentFeeDTO>  $fees
     */
    public static function read(array $fees): self
    {
        return new self(FeeScheduleOutcome::Read, $fees);
    }

    public static function unavailable(): self
    {
        return new self(FeeScheduleOutcome::Unavailable, []);
    }

    public function isRead(): bool
    {
        return $this->outcome === FeeScheduleOutcome::Read;
    }
}
