<?php

declare(strict_types=1);

namespace App\Application\PersonalData\Enums;

/**
 * How reading personal data sources went (core#1055). Only `Read` is an answer. `Missing`: nobody
 * registers the source asked for (a disabled or removed module). `Failed`: a source is registered but
 * cannot be built now, shares its key with another, threw or broke the contract (warned once a day).
 * A call over every source is `Read` only when every one of them was: never a partial answer.
 */
enum PersonalDataReadOutcome: string
{
    case Read = 'read';
    case Missing = 'missing';
    case Failed = 'failed';
}
