<?php

declare(strict_types=1);

namespace App\Domain\PeriodTotals\Exceptions;

use App\Domain\PeriodTotals\PeriodTotalRule;
use InvalidArgumentException;

/** A total that cannot be reported (core#1333). It says which rule it breaks, never what it was given */
final class InvalidPeriodTotalException extends InvalidArgumentException
{
    public function __construct(public readonly PeriodTotalRule $rule)
    {
        parent::__construct(sprintf('A period total breaks a rule: %s.', $rule->value));
    }
}
