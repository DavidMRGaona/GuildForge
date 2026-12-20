<?php

declare(strict_types=1);

namespace App\Application\EventParticipants\Enums;

enum EventParticipantsOutcome: string
{
    /** Every source answered: the list is whole, maybe empty. */
    case Read = 'read';

    /** Some source could not answer: nobody can tell who took part, not even "nobody". */
    case Failed = 'failed';
}
