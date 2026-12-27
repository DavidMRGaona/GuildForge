<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use App\Application\AccountDeletion\DTOs\ModulesLeftOutDTO;

/**
 * What there is of somebody, what the site would keep if it were erased now (core#1059) and what it would
 * not reach. `acceptance()` stands for exactly that, so an erasure goes ahead only while it still holds:
 * neither something that would stay nor something that would go may be new to whoever confirmed.
 */
final readonly class PersonalDataErasurePreviewDTO
{
    /**
     * @param  list<PersonalDataSourceErasureDTO>  $kept  with why and until when, the ones to look into too
     * @param  list<PersonalDataFindingDTO>  $found  how much each source has
     */
    public function __construct(
        public array $kept,
        public ModulesLeftOutDTO $modules,
        public array $found = [],
    ) {}

    /**
     * The sources with something that goes, or is left with nothing that names the person. The ones that leave
     * only a part to look into are here and in `$kept` (core#1381).
     *
     * @return list<PersonalDataFindingDTO>
     */
    public function goes(): array
    {
        $kept = array_column(array_map(static fn (PersonalDataSourceErasureDTO $source): array => [$source->key, $source->erasure->restErased], $this->kept), 1, 0);

        return array_values(array_filter(
            $this->found,
            static fn (PersonalDataFindingDTO $source): bool => $kept[$source->key] ?? $source->records > 0,
        ));
    }

    public function acceptance(): string
    {
        return hash('sha256', json_encode([
            array_map(static fn (PersonalDataSourceErasureDTO $source): array => [
                $source->key,
                $source->erasure->retainedUntil?->format('Y-m-d'),
                $source->erasure->retentionReason,
                $source->erasure->needsReview,
                $source->erasure->atLeast,
                $source->erasure->forStaff,
                $source->erasure->restErased,
            ], $this->kept),
            $this->modules->inactive,
            $this->modules->undeclared,
            $this->modules->uninstalled,
            array_map(static fn (PersonalDataFindingDTO $source): array => [$source->key, $source->records], $this->found),
        ], JSON_THROW_ON_ERROR));
    }
}
