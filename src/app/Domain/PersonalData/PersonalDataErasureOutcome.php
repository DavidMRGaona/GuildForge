<?php

declare(strict_types=1);

namespace App\Domain\PersonalData;

/**
 * What a source did with a person's data when asked to erase it (core#1055). `Erased` is also the
 * answer when it kept nothing; `RetainedByLaw` means it keeps some of it, for a law or a legitimate
 * interest that its reason explains (everything else is gone): until a date, or without an end
 * when the administration switched its retention period off (core#1236).
 */
enum PersonalDataErasureOutcome: string
{
    case Erased = 'erased';
    case Anonymized = 'anonymized';
    case RetainedByLaw = 'retained_by_law';
}
