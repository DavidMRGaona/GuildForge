<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Sources;

use App\Application\PersonalData\Contracts\ExportsPersonalDataInBatches;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\PersonalDataBatches;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;

/**
 * A core source of accounts alone that hands its data over in batches (core#1093); exportFor() joins them.
 */
abstract class AccountScopedBatchPersonalDataSource extends AccountScopedPersonalDataSource implements ExportsPersonalDataInBatches
{
    final public function exportInBatches(PersonalDataSubject $subject): iterable
    {
        $userId = $subject->userId();

        return $userId === null ? [] : $this->batchesForAccount($userId);
    }

    final protected function exportForAccount(string $userId): PersonalDataExportDTO
    {
        return PersonalDataBatches::collect($this->batchesForAccount($userId));
    }

    /**
     * @param  string  $userId  in lower case
     * @return iterable<PersonalDataExportDTO>
     */
    abstract protected function batchesForAccount(string $userId): iterable;
}
