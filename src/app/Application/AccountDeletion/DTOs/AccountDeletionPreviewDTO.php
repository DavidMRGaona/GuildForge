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
     * @param  list<PersonalDataSourceErasureDTO>  $retained  what the site would keep, by law or not, for a while or without an end (core#1236)
     */
    public function __construct(
        public DateTimeImmutable $dueAt,
        public array $retained,
        public ModulesLeftOutDTO $modulesLeftOut,
        /** A member of the association, or it could not be told: deleting the account does not end the membership */
        public bool $associationMember,
    ) {}
}
