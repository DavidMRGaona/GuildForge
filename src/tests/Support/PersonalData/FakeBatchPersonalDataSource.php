<?php

declare(strict_types=1);

namespace Tests\Support\PersonalData;

use App\Application\PersonalData\Contracts\ExportsPersonalDataInBatches;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\PersonalDataBatches;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use Closure;

/**
 * A personal data source that hands its data over in batches (core#1093), chosen by the test. Its
 * exportFor() joins them, unless the test gives another answer.
 */
final class FakeBatchPersonalDataSource extends FakePersonalDataSource implements ExportsPersonalDataInBatches
{
    /**
     * @param  Closure(PersonalDataSubject): iterable<mixed>  $batches  mixed, since a module may hand over anything
     * @param  (Closure(PersonalDataSubject): PersonalDataExportDTO)|null  $export
     * @param  (Closure(PersonalDataSubject): PersonalDataErasureDTO)|null  $erase
     */
    public function __construct(
        string $key,
        private readonly Closure $batches,
        ?Closure $export = null,
        ?Closure $erase = null,
        string $label = 'Datos de prueba',
    ) {
        parent::__construct($key, $export ?? fn (PersonalDataSubject $subject): PersonalDataExportDTO => PersonalDataBatches::collect($this->exportInBatches($subject)), $erase, label: $label);
    }

    public function exportInBatches(PersonalDataSubject $subject): iterable
    {
        /** @var iterable<PersonalDataExportDTO> */
        return ($this->batches)($subject);
    }
}
