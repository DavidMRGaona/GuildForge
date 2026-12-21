<?php

declare(strict_types=1);

namespace App\Domain\PersonalData;

/**
 * What a source did with a person's data when asked to erase it (core#1055). `Erased` is also the
 * answer when it kept nothing; `RetainedByLaw` means a law makes it keep some of it until a date
 * (everything else is gone).
 */
enum PersonalDataErasureOutcome: string
{
    case Erased = 'erased';
    case Anonymized = 'anonymized';
    case RetainedByLaw = 'retained_by_law';
}
