<?php

declare(strict_types=1);

namespace App\Domain\Legal\Exceptions;

use App\Domain\Legal\Enums\PolicyNotAppliedReason;
use RuntimeException;

/**
 * The assembled privacy policy was not applied, and nothing was saved (core#1286). Never carries a text.
 */
final class PolicyNotAppliedException extends RuntimeException
{
    public function __construct(public readonly PolicyNotAppliedReason $reason)
    {
        parent::__construct('The assembled privacy policy was not applied: '.$reason->value.'.');
    }
}
