<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Batches;

use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use Generator;

/**
 * Batches of a source whose data has several keys (core#1093), one after another. A key with nothing is
 * still there with its empty value, as when it is all built at once, unless there is nothing at all.
 */
final class SectionsInBatches
{
    /**
     * @param  array<string, array{0: mixed, 1: iterable<array{0: mixed, 1: list<PersonalDataRecordDTO>}>}>  $sections
     *                                                                                                                  by key: its value when there is nothing, and its parts, each with its records
     * @return Generator<int, PersonalDataExportDTO>
     */
    public static function of(array $sections): Generator
    {
        $empty = [];
        $hasSomething = false;

        foreach ($sections as $key => [$nothing, $parts]) {
            $hasParts = false;

            foreach ($parts as [$value, $records]) {
                yield new PersonalDataExportDTO([...$empty, $key => $value], $records);
                $empty = [];
                $hasParts = $hasSomething = true;
            }

            if (! $hasParts) {
                $empty[$key] = $nothing;
            }
        }

        if ($hasSomething && $empty !== []) {
            yield new PersonalDataExportDTO($empty, []);
        }
    }
}
