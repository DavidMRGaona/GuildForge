<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use App\Application\AccountDeletion\DTOs\ModulesLeftOutDTO;

/**
 * What the site would keep of somebody if their data were erased now (core#1059), and what it would not
 * reach. `acceptance()` stands for exactly that, so an erasure goes ahead only while it still holds.
 */
final readonly class PersonalDataErasurePreviewDTO
{
    /**
     * @param  list<PersonalDataSourceErasureDTO>  $kept  with why and until when, the ones to look into too
     */
    public function __construct(
        public array $kept,
        public ModulesLeftOutDTO $modules,
    ) {}

    public function acceptance(): string
    {
        return hash('sha256', json_encode([
            array_map(static fn (PersonalDataSourceErasureDTO $source): array => [
                $source->key,
                $source->erasure->retainedUntil?->format('Y-m-d'),
                $source->erasure->retentionReason,
                $source->erasure->needsReview,
            ], $this->kept),
            $this->modules->inactive,
            $this->modules->undeclared,
            $this->modules->uninstalled,
        ], JSON_THROW_ON_ERROR));
    }
}
