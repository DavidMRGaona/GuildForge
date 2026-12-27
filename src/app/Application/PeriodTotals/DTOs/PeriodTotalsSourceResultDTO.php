<?php

declare(strict_types=1);

namespace App\Application\PeriodTotals\DTOs;

use App\Application\PeriodTotals\Enums\PeriodTotalsOutcome;

/**
 * What one source answered for a period (core#1333). Only a Read result is an answer: a Failed one
 * has no totals in it and must never be taken for «there was nothing».
 */
final readonly class PeriodTotalsSourceResultDTO
{
    /**
     * @param  string  $label  translated name of the source («Foro»); the type when it could not be read
     * @param  list<PeriodTotalDTO>  $totals  in the order its source gives them
     */
    private function __construct(
        public string $type,
        public string $label,
        public PeriodTotalsOutcome $outcome,
        public array $totals,
    ) {}

    /**
     * @param  list<PeriodTotalDTO>  $totals
     */
    public static function read(string $type, string $label, array $totals): self
    {
        return new self($type, $label, PeriodTotalsOutcome::Read, $totals);
    }

    public static function failed(string $type, string $label): self
    {
        return new self($type, $label, PeriodTotalsOutcome::Failed, []);
    }

    public function isRead(): bool
    {
        return $this->outcome === PeriodTotalsOutcome::Read;
    }
}
