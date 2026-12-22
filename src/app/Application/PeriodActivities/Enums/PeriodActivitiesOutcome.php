<?php

declare(strict_types=1);

namespace App\Application\PeriodActivities\Enums;

/**
 * What became of asking a source for its activities (core#1021). Only Read is an answer: whoever
 * keeps something from a source replaces or withdraws it on Read alone.
 */
enum PeriodActivitiesOutcome: string
{
    /** The source answered: its list is whole, maybe empty */
    case Read = 'read';

    /** Nobody can tell what it had: never «nothing» */
    case Failed = 'failed';

    /** No source of that type is registered: its module is not installed, is disabled or incompatible, or no longer offers it */
    case Missing = 'missing';
}
