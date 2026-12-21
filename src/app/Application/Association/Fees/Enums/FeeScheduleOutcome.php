<?php

declare(strict_types=1);

namespace App\Application\Association\Fees\Enums;

enum FeeScheduleOutcome: string
{
    /** The provider answered: the fees are the ones in force, maybe none. */
    case Read = 'read';

    /** Nobody can tell which fees are in force, not even "none": no provider, two, or one that failed. */
    case Unavailable = 'unavailable';
}
