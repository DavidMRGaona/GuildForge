<?php

declare(strict_types=1);

namespace App\Application\PersonalData\Contracts;

use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;

/**
 * Optional, for a source of personal data that may hold many thousands of rows of one person
 * (core#1093): it hands them over in batches, so a copy takes the memory of a batch and not of the
 * whole. The core reads these batches in place of exportFor(), which stays and answers the same, all at
 * once: PersonalDataBatches::collect($this->exportInBatches($subject)).
 *
 * The person gets the same as with exportFor(), in the same order:
 *
 * - the lists of a key that goes on in the next batch are joined. Only the last key of a batch may go
 *   on, and only while both values are lists: once another key begins it is closed for good;
 * - any other value goes whole in one batch;
 * - needsReview() is the only batch, and nothing at all is no batch, or an empty one.
 *
 * A batch that breaks these rules, or an exception half way, fails the source like any other: no copy.
 * Walk the rows with a stable cursor (a date and the id), never by offset: they may change meanwhile.
 */
interface ExportsPersonalDataInBatches
{
    /**
     * @return iterable<PersonalDataExportDTO>
     */
    public function exportInBatches(PersonalDataSubject $subject): iterable;
}
