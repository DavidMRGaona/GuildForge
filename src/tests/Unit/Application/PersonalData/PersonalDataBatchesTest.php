<?php

declare(strict_types=1);

namespace Tests\Unit\Application\PersonalData;

use App\Application\PersonalData\DTOs\PersonalDataAttachmentDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\PersonalData\PersonalDataBatches;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Batches that join into the export the source would give at once (core#1093), and the ones that do not.
 */
final class PersonalDataBatchesTest extends TestCase
{
    public function test_the_list_that_goes_on_is_joined_and_the_rest_stays_in_order(): void
    {
        $export = PersonalDataBatches::collect([
            self::batch(['messages' => [1, 2]], 'a'),
            self::batch(['messages' => [3]], 'b'),
            PersonalDataExportDTO::nothing(),
            self::batch(['messages' => [4], 'who' => 'anyone', 'blocks' => []], 'c'),
            self::batch(['blocks' => [['name' => 'x']]], 'd'),
            self::batch(['options' => ['a' => 1]]),
        ]);

        $this->assertSame(['messages' => [1, 2, 3, 4], 'who' => 'anyone', 'blocks' => [['name' => 'x']], 'options' => ['a' => 1]], $export->data);
        $this->assertSame(['a', 'b', 'c', 'd'], array_map(static fn (PersonalDataRecordDTO $record): string => $record->title, $export->records));
    }

    public function test_no_batches_or_only_empty_ones_are_nothing(): void
    {
        $this->assertTrue(PersonalDataBatches::collect([])->isEmpty());
        $this->assertTrue(PersonalDataBatches::collect([PersonalDataExportDTO::nothing(), PersonalDataExportDTO::nothing()])->isEmpty());
    }

    public function test_what_needs_a_review_keeps_its_mark_and_its_note(): void
    {
        $export = PersonalDataBatches::collect([PersonalDataExportDTO::nothing(), self::review()]);

        $this->assertTrue($export->needsReview);
        $this->assertSame('Hay tres fichas.', $export->forStaff);
    }

    /**
     * @return iterable<string, array{list<mixed>}>
     */
    public static function batchesThatDoNotJoin(): iterable
    {
        yield 'a key already closed' => [[self::batch(['a' => [1]]), self::batch(['b' => [1]]), self::batch(['a' => [2]])]];
        yield 'a key that goes on after another one' => [[self::batch(['a' => [1]]), self::batch(['b' => [1], 'a' => [2]])]];
        yield 'a text twice' => [[self::batch(['a' => 'x']), self::batch(['a' => 'y'])]];
        yield 'an object that goes on' => [[self::batch(['a' => ['x' => 1]]), self::batch(['a' => ['y' => 2]])]];
        yield 'a list that goes on as an object' => [[self::batch(['a' => [1]]), self::batch(['a' => ['y' => 2]])]];
        yield 'something more after a review' => [[self::review(), self::batch(['a' => 1])]];
        yield 'a review after something' => [[self::batch(['a' => 1]), self::review()]];
        yield 'something else than an export' => [[['a' => 1]]];
    }

    /**
     * @param  list<mixed>  $batches
     */
    #[DataProvider('batchesThatDoNotJoin')]
    public function test_batches_that_would_lose_or_mix_something_are_refused(array $batches): void
    {
        $sequence = new PersonalDataBatches;
        $last = array_pop($batches);

        foreach ($batches as $batch) {
            $sequence->accept($batch);
        }

        $this->expectException(InvalidArgumentException::class);
        $sequence->accept($last);
    }

    /** core#1155 */
    public function test_no_batch_loses_its_files_when_joined(): void
    {
        $with = static fn (string $name): PersonalDataExportDTO => new PersonalDataExportDTO([], [new PersonalDataRecordDTO('Respuesta', [], [new PersonalDataAttachmentDTO($name, 'image/jpeg', 1, static fn (): null => null)])]);

        $joined = PersonalDataBatches::collect([$with('a.jpg'), PersonalDataExportDTO::nothing(), $with('b.jpg')]);

        $this->assertSame(['a.jpg', 'b.jpg'], array_column($joined->attachments(), 'name'));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function batch(array $data, ?string $record = null): PersonalDataExportDTO
    {
        return new PersonalDataExportDTO($data, $record === null ? [] : [new PersonalDataRecordDTO($record, [])]);
    }

    private static function review(): PersonalDataExportDTO
    {
        return PersonalDataExportDTO::needsReview('Varias personas.', new PersonalDataRecordDTO('Ficha', []), 'Hay tres fichas.');
    }
}
