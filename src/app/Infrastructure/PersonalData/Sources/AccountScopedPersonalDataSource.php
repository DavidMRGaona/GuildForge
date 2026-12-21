<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Sources;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;

/**
 * A core source that only keeps data of accounts (core#1055): an address with no account has
 * nothing here, so it is answered without a query.
 */
abstract class AccountScopedPersonalDataSource implements PersonalDataSourceInterface
{
    final public function exportFor(PersonalDataSubject $subject): PersonalDataExportDTO
    {
        $userId = $subject->userId();

        return $userId === null ? PersonalDataExportDTO::nothing() : $this->exportForAccount($userId);
    }

    final public function eraseFor(PersonalDataSubject $subject): PersonalDataErasureDTO
    {
        $userId = $subject->userId();

        return $userId === null ? PersonalDataErasureDTO::erased() : $this->eraseForAccount($userId);
    }

    /** @param  string  $userId  in lower case */
    abstract protected function exportForAccount(string $userId): PersonalDataExportDTO;

    /** @param  string  $userId  in lower case */
    abstract protected function eraseForAccount(string $userId): PersonalDataErasureDTO;
}
