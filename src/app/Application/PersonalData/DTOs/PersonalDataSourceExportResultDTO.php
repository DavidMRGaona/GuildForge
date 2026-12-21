<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use App\Application\PersonalData\Enums\PersonalDataReadOutcome;

/**
 * A person's data from one source (core#1055). `$export` is set only when read; Missing (nobody
 * registers the key) and Failed say nothing about the person.
 */
final readonly class PersonalDataSourceExportResultDTO
{
    private function __construct(
        public PersonalDataReadOutcome $outcome,
        public ?PersonalDataSourceExportDTO $export,
    ) {}

    public static function read(PersonalDataSourceExportDTO $export): self
    {
        return new self(PersonalDataReadOutcome::Read, $export);
    }

    public static function missing(): self
    {
        return new self(PersonalDataReadOutcome::Missing, null);
    }

    public static function failed(): self
    {
        return new self(PersonalDataReadOutcome::Failed, null);
    }

    public function isRead(): bool
    {
        return $this->outcome === PersonalDataReadOutcome::Read;
    }
}
