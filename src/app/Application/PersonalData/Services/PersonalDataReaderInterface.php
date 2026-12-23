<?php

declare(strict_types=1);

namespace App\Application\PersonalData\Services;

use App\Application\PersonalData\DTOs\PersonalDataDescriptionsResultDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasuresResultDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportsResultDTO;
use App\Application\PersonalData\DTOs\PersonalDataSourceExportResultDTO;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;

/**
 * How consumers read personal data sources (core#1055), instead of calling them: it builds each
 * source for the call, catches anything it throws, checks what it returns and warns once a day per
 * source and reason (`personal_data:warned:`, keys and classes only, never the person). It never
 * throws. It fails closed: a call over every source is Read only when every registered source
 * answered, so an export never leaves a module out and an erasure never stops half way. Bound
 * scoped.
 */
interface PersonalDataReaderInterface
{
    public function describe(): PersonalDataDescriptionsResultDTO;

    public function exportFor(PersonalDataSubject $subject): PersonalDataExportsResultDTO;

    /** One source: Missing when nobody registers the key */
    public function exportFrom(string $key, PersonalDataSubject $subject): PersonalDataSourceExportResultDTO;

    /**
     * Erases the subject from every source, all or nothing in the database: one transaction (a
     * savepoint inside the caller's) that is rolled back when any source fails. `core.account` goes
     * last, so every other source still finds the account as it was.
     */
    public function eraseFor(PersonalDataSubject $subject): PersonalDataErasuresResultDTO;

    /**
     * What eraseFor() would answer now, erasing nothing (core#1057): every source runs its eraseFor()
     * in a transaction that is always rolled back, and what waits for the commit never happens. It fails
     * whenever eraseFor() would. Days of what is retained are counted as if it were
     * erased now; what is kept without an end has none.
     * Costs as much as an erasure, row locks included: for a page somebody opens, never for a list.
     */
    public function previewErasure(PersonalDataSubject $subject): PersonalDataErasuresResultDTO;
}
