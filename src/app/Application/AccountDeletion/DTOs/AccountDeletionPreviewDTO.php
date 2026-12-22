<?php

declare(strict_types=1);

namespace App\Application\AccountDeletion\DTOs;

use App\Application\PersonalData\DTOs\PersonalDataSourceErasureDTO;
use DateTimeImmutable;

/** What deleting an account would mean if it were asked for now (core#1057) */
final readonly class AccountDeletionPreviewDTO
{
    /**
     * @param  DateTimeImmutable  $dueAt  when its data would go
     * @param  list<PersonalDataSourceErasureDTO>  $retainedByLaw  what the law would make the site keep
     * @param  list<string>  $inactiveModules  installed modules not running now: they would keep their data
     */
    public function __construct(
        public DateTimeImmutable $dueAt,
        public array $retainedByLaw,
        public array $inactiveModules,
    ) {}
}
