<?php

declare(strict_types=1);

namespace App\Domain\PersonalData\Requests;

/**
 * What the administration did with somebody's personal data (core#1059): handed a copy over, or erased it.
 */
enum PersonalDataRequestAction: string
{
    case Exported = 'exported';

    case Erased = 'erased';
}
