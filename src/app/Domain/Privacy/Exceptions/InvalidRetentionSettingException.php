<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Exceptions;

use App\Domain\Privacy\Enums\RetentionPeriodKey;
use DomainException;

/**
 * A retention period cannot be saved as asked (core#1056). Nothing is saved: the page says which
 * period and why.
 */
final class InvalidRetentionSettingException extends DomainException
{
    private function __construct(
        string $message,
        public readonly ?RetentionPeriodKey $period,
        public readonly string $reason,
    ) {
        parent::__construct($message);
    }

    public static function unknownPeriod(): self
    {
        return new self('There is no such retention period.', null, 'unknown_period');
    }

    public static function outOfBounds(RetentionPeriodKey $period): self
    {
        return new self("The retention period {$period->value} must be between {$period->minimum()} and {$period->maximum()}.", $period, 'out_of_bounds');
    }

    public static function cannotBeDisabled(RetentionPeriodKey $period): self
    {
        return new self("The retention period {$period->value} cannot be switched off.", $period, 'cannot_be_disabled');
    }

    public static function disablingNotAccepted(RetentionPeriodKey $period): self
    {
        return new self("Switching the retention period {$period->value} off was not accepted.", $period, 'not_accepted');
    }

    public static function shorteningNotAccepted(RetentionPeriodKey $period): self
    {
        return new self("Shortening the retention period {$period->value} was not accepted.", $period, 'not_accepted');
    }

    /** Changed by somebody else since the caller read it (or never read): nothing is saved over it */
    public static function changedMeanwhile(RetentionPeriodKey $period): self
    {
        return new self("The retention period {$period->value} changed since it was read.", $period, 'changed_meanwhile');
    }
}
