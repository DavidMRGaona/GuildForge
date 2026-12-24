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
 * tell whose it is.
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
    }

    public static function nothing(): self
    {
        return new self([], []);
    }

    /**
     * In place of what was found when the source cannot tell whose it is (core#1059): several records
     * share the address, for example. The person reads the record, which says so and what to do.
     */
    public static function needsReview(string $notice, PersonalDataRecordDTO $record): self
    {
        if (trim($notice) === '') {
            throw new InvalidArgumentException('An export that needs a review says why.');
        }

        return new self(['notice' => $notice], [$record], needsReview: true);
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
