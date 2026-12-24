<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use App\Application\AccountDeletion\DTOs\ModulesLeftOutDTO;

/**
 * Somebody's data was erased (core#1059): what the site keeps all the same, and what it did not reach.
 */
final readonly class PersonalDataErasedDTO
{
    /**
     * @param  list<PersonalDataSourceErasureDTO>  $kept  with why and until when, the ones to look into too
     * @param  bool  $addressUnreadable  only what is tied to the account's id was erased
     */
    public function __construct(
        public array $kept,
        public ModulesLeftOutDTO $modules,
        public bool $addressUnreadable = false,
    ) {}
}
