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
     * @param  bool  $addressLeftOut  an account went by its id alone, since its address is not verified or cannot
     *                                be read: what was kept under that address was not looked for
     * @param  int  $otherAccounts  accounts that name the address without having proved it, left as they were
     * @param  bool  $followUpFailed  it is all erased, but something that comes after failed (telling another service, for example)
     */
    public function __construct(
        public array $kept,
        public ModulesLeftOutDTO $modules,
        public bool $addressLeftOut = false,
        public int $otherAccounts = 0,
        public bool $followUpFailed = false,
    ) {}
}
