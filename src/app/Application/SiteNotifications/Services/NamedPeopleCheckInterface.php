<?php

declare(strict_types=1);

namespace App\Application\SiteNotifications\Services;

use App\Application\SiteNotifications\DTOs\NamedPeopleSweepDTO;
use App\Domain\PersonalData\ValueObjects\PersonReference;

/**
 * Whether the records of modules that notices name are still somebody (core#1216), once the notice is
 * stored. Accounts are checked before, when it is delivered (NamedPeople::anyErased()).
 */
interface NamedPeopleCheckInterface
{
    /**
     * Called once a notice or a digest line that names them is stored. Outside a transaction it is done
     * at once, waiting a few seconds for an erasure under way; inside one, when it commits, and never if
     * it does not. Whoever is nobody any more is forgotten, from every notice. It never throws: what
     * fails, or takes too long, is logged once a day, stays as it is and is asked again by sweep().
     *
     * @param  list<PersonReference>  $people
     * @return bool whether any of them was found to be nobody by now, so nobody is to be told of the notice
     */
    public function afterStoring(array $people): bool;

    /**
     * Goes over everybody named by the notices stored and the lines waiting for the digest: for a check
     * that failed, or a process that ended before it.
     */
    public function sweep(): NamedPeopleSweepDTO;
}
