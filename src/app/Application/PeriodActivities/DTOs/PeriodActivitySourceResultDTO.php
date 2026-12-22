<?php

declare(strict_types=1);

namespace App\Application\PeriodActivities\DTOs;

use App\Application\PeriodActivities\Enums\PeriodActivitiesOutcome;

/**
 * What one source answered for a period (core#1021). Only a Read result is an answer: a Failed one
 * has no activities in it and must never be taken as «there were none».
 */
final readonly class PeriodActivitySourceResultDTO
{
    /**
     * @param  string  $label  translated name of what it reports («Partidas»); the type when it could not be read
     * @param  list<PeriodActivityDTO>  $activities
     */
    private function __construct(
        public string $type,
        public string $label,
        public PeriodActivitiesOutcome $outcome,
        public array $activities,
    ) {}

    /**
     * @param  list<PeriodActivityDTO>  $activities
     */
    public static function read(string $type, string $label, array $activities): self
    {
        return new self($type, $label, PeriodActivitiesOutcome::Read, $activities);
    }

    public static function failed(string $type, string $label): self
    {
        return new self($type, $label, PeriodActivitiesOutcome::Failed, []);
    }

    public function isRead(): bool
    {
        return $this->outcome === PeriodActivitiesOutcome::Read;
    }
}
