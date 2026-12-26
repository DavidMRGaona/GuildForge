<?php

declare(strict_types=1);

namespace App\Application\PeriodTotals\Enums;

/**
 * What became of asking a source for its totals (core#1333). Only Read is an answer: whoever keeps
 * something from a source replaces or withdraws it on Read alone.
 */
enum PeriodTotalsOutcome: string
{
    case Read = 'read';
    /** Nobody can tell how much there was: never a 0 */
    case Failed = 'failed';
    /** No source of that type is registered: its module is not installed, is disabled or incompatible, or no longer offers it */
    case Missing = 'missing';
}
