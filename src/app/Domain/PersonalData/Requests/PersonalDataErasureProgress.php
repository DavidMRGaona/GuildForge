<?php

declare(strict_types=1);

namespace App\Domain\PersonalData\Requests;

/**
 * How far an erasure got (core#1059), told the same to the administration and to the person.
 */
enum PersonalDataErasureProgress: string
{
    /** Everything there was is gone, or kept for a reason the person is told */
    case Complete = 'complete';

    /** Something is gone, and something still has to be looked into */
    case Partial = 'partial';

    /** Nothing that was found is known to be gone: somebody has to look into it first */
    case Pending = 'pending';
}
