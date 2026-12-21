<?php

declare(strict_types=1);

namespace Tests\Support\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use Closure;

/**
 * A personal data source whose answers a test chooses (core#1055): a key, and closures for export
 * and erasure (nothing and erased() by default). Bind it under a container id to register it.
 */
class FakePersonalDataSource implements PersonalDataSourceInterface
{
    /** @var list<PersonalDataSubject> */
    public array $erased = [];

    /**
     * @param  (Closure(PersonalDataSubject): PersonalDataExportDTO)|null  $export
     * @param  (Closure(PersonalDataSubject): PersonalDataErasureDTO)|null  $erase
     * @param  (Closure(): array<mixed>)|null  $describe
     */
    public function __construct(
        private readonly string $key = 'core.fake',
        private readonly ?Closure $export = null,
        private readonly ?Closure $erase = null,
        private readonly ?Closure $describe = null,
        private readonly string $label = 'Datos de prueba',
    ) {}

    public function key(): string
    {
        return $this->key;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function describe(): array
    {
        if ($this->describe instanceof Closure) {
            /** @var list<PersonalDataCategoryDTO> */
            return ($this->describe)();
        }

        return [new PersonalDataCategoryDTO('Nombre', 'Probar el contrato', PersonalDataLegalBasis::Consent)];
    }

    public function exportFor(PersonalDataSubject $subject): PersonalDataExportDTO
    {
        return $this->export instanceof Closure ? ($this->export)($subject) : PersonalDataExportDTO::nothing();
    }

    public function eraseFor(PersonalDataSubject $subject): PersonalDataErasureDTO
    {
        $this->erased[] = $subject;

        return $this->erase instanceof Closure ? ($this->erase)($subject) : PersonalDataErasureDTO::erased();
    }
}
