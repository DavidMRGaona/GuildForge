<?php

declare(strict_types=1);

namespace App\Application\PersonalData\Services;

use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\Enums\PersonalDataReadOutcome;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use Closure;

/**
 * Reads one source batch by batch (core#1093), for whoever writes a person's data down or only counts
 * it: PersonalDataReaderInterface::exportFrom() without having it all in memory. The same checks, the
 * same warnings, and it fails closed in the same cases. Apart from that interface, so whoever stands in
 * for it in a test keeps working.
 */
interface PersonalDataBatchReaderInterface
{
    /**
     * A source that does not hand its data over in batches gives one. Empty batches are left out, so
     * `$take` is never called for somebody the source keeps nothing of. Failed may come after some batches
     * were taken: whoever takes them throws all of it away. What `$take` throws goes up, blamed on nobody.
     *
     * @param  Closure(PersonalDataExportDTO): void  $take
     */
    public function readInBatches(string $key, PersonalDataSubject $subject, Closure $take): PersonalDataReadOutcome;
}
