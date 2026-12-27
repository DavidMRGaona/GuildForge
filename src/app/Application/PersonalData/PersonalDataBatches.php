<?php

declare(strict_types=1);

namespace App\Application\PersonalData;

use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use InvalidArgumentException;

/**
 * The batches of one source for one person (core#1093), in the order they come: checks that they join
 * into one export, as ExportsPersonalDataInBatches says, and joins them for whoever wants it whole.
 */
final class PersonalDataBatches
{
    /** @var array<string, true> */
    private array $seen = [];

    /** The last key, which may go on in the next batch while it is a list */
    private ?string $open = null;

    private bool $goesOn = false;

    private bool $hasSomething = false;

    private bool $needsReview = false;

    /**
     * The next batch, once it is known to follow the ones before.
     *
     * @throws InvalidArgumentException when it does not
     */
    public function accept(mixed $batch): PersonalDataExportDTO
    {
        // Whatever its PHPDoc says, a module may hand over anything
        if (! $batch instanceof PersonalDataExportDTO) {
            throw new InvalidArgumentException('A batch of personal data is a PersonalDataExportDTO.');
        }

        if ($batch->isEmpty()) {
            return $batch;
        }

        if ($this->needsReview || ($batch->needsReview && $this->hasSomething)) {
            throw new InvalidArgumentException('What needs a review is the only batch.');
        }

        $this->hasSomething = true;
        $this->needsReview = $batch->needsReview;
        $first = array_key_first($batch->data);

        foreach ($batch->data as $key => $value) {
            $isList = is_array($value) && array_is_list($value);

            if (isset($this->seen[$key]) && ($key !== $first || $key !== $this->open || ! $this->goesOn || ! $isList)) {
                throw new InvalidArgumentException('Only the list at the end of a batch goes on in the next one.');
            }

            $this->seen[$key] = true;
            $this->open = $key;
            $this->goesOn = $isList;
        }

        return $batch;
    }

    /**
     * Everything at once, for exportFor().
     *
     * @param  iterable<PersonalDataExportDTO>  $batches
     */
    public static function collect(iterable $batches): PersonalDataExportDTO
    {
        $sequence = new self;
        $data = [];
        $records = [];

        foreach ($batches as $batch) {
            $batch = $sequence->accept($batch);

            if ($batch->needsReview) {
                $review = $batch;
            }

            foreach ($batch->data as $key => $value) {
                if (is_array($value) && is_array($data[$key] ?? null)) {
                    array_push($data[$key], ...$value);
                } else {
                    $data[$key] = $value;
                }
            }

            array_push($records, ...$batch->records);
        }

        return $review ?? new PersonalDataExportDTO($data, $records);
    }
}
