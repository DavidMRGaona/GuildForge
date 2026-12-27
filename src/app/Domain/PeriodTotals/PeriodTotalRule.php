<?php

declare(strict_types=1);

namespace App\Domain\PeriodTotals;

/** The rules a total must keep to be reported (core#1333); the value is the reason the log gives */
enum PeriodTotalRule: string
{
    /** Not in snake_case: it could be an id or a title */
    case InvalidKey = 'invalid_key';

    case BlankLabel = 'blank_label';
    case NegativeCount = 'negative_count';
}
