<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use App\Application\PersonalData\PersonalDataContractChecks;
use InvalidArgumentException;
use JsonException;

/**
 * Everything a source keeps of one person (core#1055), twice: `$data` for the JSON file of the
 * export (portability: machine-readable keys, ISO 8601 dates, ids of things), and `$records` for the
 * readable page (titles and values as text). Both hold the same data; `nothing()` when there is none.
 * `$data` has named keys at the top and holds only what JSON encodes as it is: arrays, strings,
 * numbers, booleans and null.
 * With `$needsReview` (core#1059) it holds only a notice: something was found, and the source cannot
 * tell whose it is. `$forStaff` says to whoever answers the request what was found and where to sort it
 * out (core#1165): it is in neither version, so the person never gets it.
 */
final readonly class PersonalDataExportDTO
{
    /**
     * @param  array<string, mixed>  $data
     * @param  list<PersonalDataRecordDTO>  $records
     */
    public function __construct(
        public array $data,
        public array $records,
        public bool $needsReview = false,
        public ?string $forStaff = null,
    ) {
        if (! PersonalDataContractChecks::hasNamedKeys($data)) {
            throw new InvalidArgumentException('Personal data for the export has named keys at the top.');
        }

        self::assertPlainValues($data);

        try {
            json_encode($data, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('Personal data for the export must encode as JSON.');
        }

        if (! PersonalDataContractChecks::isListOf($records, PersonalDataRecordDTO::class)) {
            throw new InvalidArgumentException('Personal data records are a list of PersonalDataRecordDTO.');
        }

        if ($forStaff !== null && (! $needsReview || trim($forStaff) === '' || mb_strlen($forStaff) > PersonalDataErasureDTO::MAX_REASON_LENGTH)) {
            throw new InvalidArgumentException('Only an export that needs a review has a note for whoever answers, of at most '.PersonalDataErasureDTO::MAX_REASON_LENGTH.' characters.');
        }

        if ($needsReview && $this->attachments() !== []) {
            throw new InvalidArgumentException('An export that cannot tell whose something is hands over no file.');
        }

        // Shown next to what the person is told: without it nobody would ever see the note
        if ($forStaff !== null && (! is_string($data['notice'] ?? null) || trim($data['notice']) === '')) {
            throw new InvalidArgumentException('An export with a note for whoever answers also has the notice for the person.');
        }
    }

    public static function nothing(): self
    {
        return new self([], []);
    }

    /**
     * In place of what was found when the source cannot tell whose it is (core#1059): several records
     * share the address, for example. The person reads the record, which says so and what to do.
     *
     * @param  string|null  $forStaff  only for whoever answers the request (core#1165), never repeated in the notice or the record
     */
    public static function needsReview(string $notice, PersonalDataRecordDTO $record, ?string $forStaff = null): self
    {
        if (trim($notice) === '') {
            throw new InvalidArgumentException('An export that needs a review says why.');
        }

        return new self(['notice' => $notice], [$record], needsReview: true, forStaff: $forStaff);
    }

    /**
     * The files of every record (core#1155), in their order.
     *
     * @return list<PersonalDataAttachmentDTO>
     */
    public function attachments(): array
    {
        return array_merge(...array_map(static fn (PersonalDataRecordDTO $record): array => $record->attachments, $this->records));
    }

    public function isEmpty(): bool
    {
        return $this->data === [] && $this->records === [];
    }

    /**
     * @param  array<mixed>  $values
     */
    private static function assertPlainValues(array $values): void
    {
        foreach ($values as $value) {
            if (is_array($value)) {
                self::assertPlainValues($value);
            } elseif (! is_scalar($value) && $value !== null) {
                // An object would encode as whatever it chooses, maybe more than it shows
                throw new InvalidArgumentException('Personal data for the export holds arrays, strings, numbers, booleans and null only.');
            }
        }
    }
}
