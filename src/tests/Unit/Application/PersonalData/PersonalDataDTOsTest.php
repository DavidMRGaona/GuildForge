<?php

declare(strict_types=1);

namespace Tests\Unit\Application\PersonalData;

use App\Application\PersonalData\DTOs\PersonalDataAttachmentDTO;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Domain\PersonalData\PersonalDataErasureOutcome;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use Carbon\CarbonImmutable;
use Closure;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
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

    /**
     * @return iterable<string, array{Closure(): mixed}>
     */
    public static function filesThatAreRefused(): iterable
    {
        $file = static fn (string $name = 'foto.jpg', string $type = 'image/jpeg', int $bytes = 1): PersonalDataAttachmentDTO => new PersonalDataAttachmentDTO($name, $type, $bytes, static fn (): null => null);

        yield 'no name' => [static fn (): mixed => $file(name: ' ')];
        yield 'a name that is no text' => [static fn (): mixed => $file(name: "fo\xB1to")];
        yield 'no type' => [static fn (): mixed => $file(type: 'jpg')];
        yield 'less than nothing' => [static fn (): mixed => $file(bytes: -1)];
        // @phpstan-ignore argument.type (a module may hand over anything)
        yield 'something else in its place' => [static fn (): mixed => new PersonalDataRecordDTO('Respuesta', [], ['foto.jpg'])];
        yield 'when nobody knows whose it is' => [static fn (): mixed => PersonalDataExportDTO::needsReview('Varias personas.', new PersonalDataRecordDTO('Ficha', [], [$file()]))];
    }

    /**
     * @param  Closure(): mixed  $make
     */
    #[DataProvider('filesThatAreRefused')]
    public function test_a_file_of_the_person_is_checked(Closure $make): void
    {
        $this->expectException(InvalidArgumentException::class);

        $make();
    }

    /** core#1155: files go with their record, so whoever looks at the records cannot lose them */
    public function test_files_go_with_their_record_unopened_and_unnamed_when_dumped(): void
    {
        $file = new PersonalDataAttachmentDTO('dni-ana.jpg', 'image/jpeg', 3, static fn (): never => throw new RuntimeException('opened'));
        $export = new PersonalDataExportDTO([], [new PersonalDataRecordDTO('Respuesta', [], [$file])]);

        $this->assertFalse($export->isEmpty());
        $this->assertSame([$file], $export->attachments());
        $this->assertStringNotContainsString('ana', print_r($file, true));

        $this->expectException(LogicException::class);
        serialize($file);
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

    /** core#1165: nobody can say the day yet, only that it will not be before this one */
    public function test_what_is_kept_at_least_until_a_day_says_so(): void
    {
        $erasure = PersonalDataErasureDTO::retainedAtLeastUntil(new \DateTimeImmutable('2033-01-15 17:30:00'), 'El cargo sigue vigente.');

        $this->assertSame(PersonalDataErasureOutcome::RetainedByLaw, $erasure->outcome, 'Whoever only knows the three outcomes still tells it as kept.');
        $this->assertSame('2033-01-15', $erasure->retainedUntil?->toDateString());
        $this->assertSame('El cargo sigue vigente.', $erasure->retentionReason);
        $this->assertTrue($erasure->atLeast);
        $this->assertFalse($erasure->needsReview);
        $this->assertFalse($erasure->isRetainedIndefinitely());
    }

    public function test_only_what_is_kept_at_least_until_a_day_says_so(): void
    {
        $this->assertFalse(PersonalDataErasureDTO::erased()->atLeast);
        $this->assertFalse(PersonalDataErasureDTO::anonymized()->atLeast);
        $this->assertFalse(PersonalDataErasureDTO::retainedByLaw(CarbonImmutable::tomorrow(), 'Art. 32 LOPDGDD')->atLeast);
        $this->assertFalse(PersonalDataErasureDTO::retainedIndefinitely('Sin plazo.')->atLeast);
        $this->assertFalse(PersonalDataErasureDTO::needsReview(CarbonImmutable::tomorrow(), 'Varias personas.')->atLeast);
    }

    public function test_the_earliest_day_is_still_to_come_and_has_a_reason(): void
    {
        foreach ([[CarbonImmutable::today(), 'Motivo'], [CarbonImmutable::tomorrow(), ' ']] as [$until, $reason]) {
            try {
                PersonalDataErasureDTO::retainedAtLeastUntil($until, $reason);
                $this->fail('What is kept needs a day to come, and why.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** core#1059: nobody can tell yet whose it is, so nothing was touched and somebody has to look into it */
    public function test_what_needs_a_review_is_kept_until_the_day_to_answer_and_says_so(): void
    {
        $erasure = PersonalDataErasureDTO::needsReview(new \DateTimeImmutable('2033-01-15 17:30:00'), 'Varias personas usan este email.');

        $this->assertSame(PersonalDataErasureOutcome::RetainedByLaw, $erasure->outcome, 'Whoever only knows the three outcomes still tells it as kept.');
        $this->assertSame('2033-01-15', $erasure->retainedUntil?->toDateString());
        $this->assertSame('Varias personas usan este email.', $erasure->retentionReason);
        $this->assertTrue($erasure->needsReview);
        $this->assertFalse($erasure->isRetainedIndefinitely());
    }

    /** core#1381: without saying more, nothing was touched, as every module that already uses it means */
    public function test_what_needs_a_review_says_whether_the_rest_went(): void
    {
        $untouched = PersonalDataErasureDTO::needsReview(CarbonImmutable::tomorrow(), 'Varias personas.', 'Hay dos fichas.');
        $rest = PersonalDataErasureDTO::needsReview(CarbonImmutable::tomorrow(), 'Un teléfono junto a otros.', restErased: true);

        $this->assertFalse($untouched->restErased);
        $this->assertTrue($rest->restErased);
        $this->assertTrue($rest->needsReview, 'The request waits in both cases.');
        $this->assertSame(PersonalDataErasureOutcome::RetainedByLaw, $rest->outcome);
        $this->assertNull($rest->forStaff);

        foreach ([PersonalDataErasureDTO::erased(), PersonalDataErasureDTO::anonymized(), PersonalDataErasureDTO::retainedIndefinitely('Sin plazo.')] as $other) {
            $this->assertFalse($other->restErased);
        }
    }

    public function test_only_what_needs_a_review_says_so(): void
    {
        $this->assertFalse(PersonalDataErasureDTO::erased()->needsReview);
        $this->assertFalse(PersonalDataErasureDTO::anonymized()->needsReview);
        $this->assertFalse(PersonalDataErasureDTO::retainedByLaw(CarbonImmutable::tomorrow(), 'Art. 32 LOPDGDD')->needsReview);
        $this->assertFalse(PersonalDataErasureDTO::retainedIndefinitely('Sin plazo.')->needsReview);
    }

    public function test_a_review_needs_a_day_to_come_and_a_reason(): void
    {
        foreach ([[CarbonImmutable::today(), 'Motivo'], [CarbonImmutable::tomorrow(), ' ']] as [$until, $reason]) {
            try {
                PersonalDataErasureDTO::needsReview($until, $reason);
                $this->fail('A review needs until when to answer, and why.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_an_export_that_needs_a_review_holds_the_notice_and_nothing_else(): void
    {
        $record = new PersonalDataRecordDTO('Ficha', ['Aviso' => 'Varias personas usan este email.']);
        $export = PersonalDataExportDTO::needsReview('Varias personas usan este email.', $record);

        $this->assertTrue($export->needsReview);
        $this->assertFalse($export->isEmpty());
        $this->assertSame(['notice' => 'Varias personas usan este email.'], $export->data);
        $this->assertSame([$record], $export->records);
        $this->assertFalse(PersonalDataExportDTO::nothing()->needsReview);
        $this->assertFalse((new PersonalDataExportDTO(['a' => 1], []))->needsReview);
    }

    /** What only whoever answers the request reads goes apart from everything the person gets */
    public function test_a_review_may_carry_a_note_for_whoever_answers(): void
    {
        $record = new PersonalDataRecordDTO('Ficha', ['Aviso' => 'Varias personas usan este email.']);
        $erasure = PersonalDataErasureDTO::needsReview(CarbonImmutable::tomorrow(), 'Varias personas usan este email.', 'Hay tres fichas.');
        $export = PersonalDataExportDTO::needsReview('Varias personas usan este email.', $record, 'Hay tres fichas.');

        $this->assertSame('Hay tres fichas.', $erasure->forStaff);
        $this->assertSame('Varias personas usan este email.', $erasure->retentionReason);
        $this->assertSame('Hay tres fichas.', $export->forStaff);
        $this->assertSame(['notice' => 'Varias personas usan este email.'], $export->data);
        $this->assertSame([$record], $export->records);
        $this->assertNull(PersonalDataErasureDTO::needsReview(CarbonImmutable::tomorrow(), 'Varias personas.')->forStaff);
        $this->assertNull(PersonalDataExportDTO::needsReview('Varias personas.', $record)->forStaff);
        $this->assertNull(PersonalDataExportDTO::nothing()->forStaff);
    }

    public function test_a_note_for_whoever_answers_says_something_and_is_short(): void
    {
        foreach ([' ', str_repeat('a', PersonalDataErasureDTO::MAX_REASON_LENGTH + 1)] as $note) {
            foreach ([
                static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(CarbonImmutable::tomorrow(), 'Varias personas.', $note),
                static fn (): PersonalDataExportDTO => PersonalDataExportDTO::needsReview('Varias personas.', new PersonalDataRecordDTO('Ficha', []), $note),
            ] as $build) {
                try {
                    $build();
                    $this->fail('An empty or endless note must not pass.');
                } catch (InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function test_only_an_export_that_needs_a_review_carries_a_note(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PersonalDataExportDTO(['a' => 1], [], forStaff: 'Hay tres fichas.');
    }

    /** The panel shows it next to what the person is told: alone, nobody would ever see it */
    public function test_a_note_for_whoever_answers_goes_with_the_notice_for_the_person(): void
    {
        foreach ([[], ['a' => 1], ['notice' => ' '], ['notice' => ['Varias personas.']]] as $data) {
            try {
                new PersonalDataExportDTO($data, [], needsReview: true, forStaff: 'Hay tres fichas.');
                $this->fail('A note nobody would see must not pass.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertTrue((new PersonalDataExportDTO(['a' => 1], [], needsReview: true))->needsReview, 'Without a note nothing changes.');
    }

    public function test_an_export_that_needs_a_review_says_why(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PersonalDataExportDTO::needsReview(' ', new PersonalDataRecordDTO('Ficha', []));
    }
}
