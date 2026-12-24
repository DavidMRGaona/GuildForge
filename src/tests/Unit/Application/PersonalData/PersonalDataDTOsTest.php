<?php

declare(strict_types=1);

namespace Tests\Unit\Application\PersonalData;

use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Domain\PersonalData\PersonalDataErasureOutcome;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use stdClass;

final class PersonalDataDTOsTest extends TestCase
{
    public function test_a_category_needs_a_label_and_a_purpose(): void
    {
        $category = new PersonalDataCategoryDTO('Nombre y email', 'Organizar las partidas', PersonalDataLegalBasis::Contract);

        $this->assertSame('Nombre y email', $category->label);
        $this->assertSame(PersonalDataLegalBasis::Contract, $category->legalBasis);

        $this->expectException(InvalidArgumentException::class);
        new PersonalDataCategoryDTO('Nombre', '  ', PersonalDataLegalBasis::Consent);
    }

    public function test_a_category_label_is_short(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PersonalDataCategoryDTO(str_repeat('a', 121), 'Finalidad', PersonalDataLegalBasis::Consent);
    }

    public function test_nothing_is_an_empty_export(): void
    {
        $this->assertTrue(PersonalDataExportDTO::nothing()->isEmpty());
        $this->assertFalse((new PersonalDataExportDTO(['name' => 'Ana'], [new PersonalDataRecordDTO('Cuenta', ['Nombre' => 'Ana'])]))->isEmpty());
    }

    public function test_export_data_must_encode_as_json(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PersonalDataExportDTO(['bad' => "\xB1\x31"], []);
    }

    public function test_export_data_holds_no_objects(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PersonalDataExportDTO(['object' => new stdClass], []);
    }

    public function test_export_data_has_named_keys_at_the_top(): void
    {
        $this->expectException(InvalidArgumentException::class);

        /** @phpstan-ignore argument.type */
        new PersonalDataExportDTO(['Ana', 'Luis'], []);
    }

    public function test_records_are_records(): void
    {
        $this->expectException(InvalidArgumentException::class);

        /** @phpstan-ignore argument.type */
        new PersonalDataExportDTO([], ['not a record']);
    }

    public function test_a_record_has_a_title_and_text_fields(): void
    {
        $record = new PersonalDataRecordDTO('Mesa', ['Fecha' => '1 de enero de 2027', 'Notas' => '']);

        $this->assertSame(['Fecha' => '1 de enero de 2027', 'Notas' => ''], $record->fields);

        $this->expectException(InvalidArgumentException::class);
        /** @phpstan-ignore argument.type */
        new PersonalDataRecordDTO('Mesa', ['Plazas' => 3]);
    }

    public function test_a_record_needs_a_title(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PersonalDataRecordDTO(' ', []);
    }

    public function test_erased_and_anonymized_carry_no_retention(): void
    {
        $this->assertSame(PersonalDataErasureOutcome::Erased, PersonalDataErasureDTO::erased()->outcome);
        $this->assertNull(PersonalDataErasureDTO::erased()->retainedUntil);
        $this->assertSame(PersonalDataErasureOutcome::Anonymized, PersonalDataErasureDTO::anonymized()->outcome);
        $this->assertNull(PersonalDataErasureDTO::anonymized()->retentionReason);
    }

    public function test_retained_by_law_carries_a_date_and_a_reason(): void
    {
        $erasure = PersonalDataErasureDTO::retainedByLaw(new \DateTimeImmutable('2033-01-15 17:30:00'), 'Art. 32 LOPDGDD');

        $this->assertSame(PersonalDataErasureOutcome::RetainedByLaw, $erasure->outcome);
        $this->assertInstanceOf(CarbonImmutable::class, $erasure->retainedUntil);
        $this->assertSame('2033-01-15', $erasure->retainedUntil->toDateString());
        $this->assertSame('Art. 32 LOPDGDD', $erasure->retentionReason);
    }

    public function test_a_retention_that_already_ended_is_refused(): void
    {
        foreach ([CarbonImmutable::yesterday(), CarbonImmutable::today()->setTime(23, 59)] as $until) {
            try {
                PersonalDataErasureDTO::retainedByLaw($until, 'Art. 32 LOPDGDD');
                $this->fail('A retention that ended is no reason to keep anything: erase it.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(PersonalDataErasureOutcome::RetainedByLaw, PersonalDataErasureDTO::retainedByLaw(CarbonImmutable::tomorrow(), 'Art. 32 LOPDGDD')->outcome);
    }

    public function test_retained_by_law_needs_a_reason(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PersonalDataErasureDTO::retainedByLaw(new \DateTimeImmutable('2033-01-15'), ' ');
    }

    /** core#1236: the period that covers it is switched off, so there is no day to give */
    public function test_what_is_kept_without_an_end_has_a_reason_and_no_date(): void
    {
        $erasure = PersonalDataErasureDTO::retainedIndefinitely('La asociación conserva su libro de socios.');

        $this->assertSame(PersonalDataErasureOutcome::RetainedByLaw, $erasure->outcome);
        $this->assertNull($erasure->retainedUntil);
        $this->assertSame('La asociación conserva su libro de socios.', $erasure->retentionReason);
        $this->assertTrue($erasure->isRetainedIndefinitely());
    }

    public function test_only_what_is_kept_without_an_end_says_so(): void
    {
        $this->assertFalse(PersonalDataErasureDTO::erased()->isRetainedIndefinitely());
        $this->assertFalse(PersonalDataErasureDTO::anonymized()->isRetainedIndefinitely());
        $this->assertFalse(PersonalDataErasureDTO::retainedByLaw(CarbonImmutable::tomorrow(), 'Art. 32 LOPDGDD')->isRetainedIndefinitely());
    }

    public function test_keeping_without_an_end_needs_a_reason_too(): void
    {
        foreach ([' ', str_repeat('a', PersonalDataErasureDTO::MAX_REASON_LENGTH + 1)] as $reason) {
            try {
                PersonalDataErasureDTO::retainedIndefinitely($reason);
                $this->fail('Nothing is kept without saying why.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
