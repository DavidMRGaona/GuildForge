<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use App\Application\AccountDeletion\DTOs\ModulesLeftOutDTO;

/**
 * Where there is data of somebody (core#1059): every source, the ones with nothing too, and the modules
 * the answer does not cover.
 */
final readonly class PersonalDataFindingsDTO
{
    /**
     * @param  list<PersonalDataFindingDTO>  $sources
     */
    public function __construct(
        public array $sources,
        public ModulesLeftOutDTO $modules,
    ) {}
}
