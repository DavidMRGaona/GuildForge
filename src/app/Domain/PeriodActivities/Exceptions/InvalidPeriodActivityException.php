<?php

declare(strict_types=1);

namespace App\Domain\PeriodActivities\Exceptions;

use App\Domain\Activity\ActivityIdentifierRule;
use App\Domain\PeriodActivities\PeriodActivityRule;
use InvalidArgumentException;
use Throwable;

/**
 * An activity that cannot be reported (core#1021): it breaks a rule of the contract (`$rule`), or
 * something else failed while it was built (`$causedBy`, the class of what was thrown). `$activityId`
 * says which one, when it is known, so whoever reads the log finds the row to mend.
 *
 * Neither the message nor the properties carry anything else of the activity: a title, a person's
 * account or an id that is not stable (it may be a title) is never repeated.
 */
final class InvalidPeriodActivityException extends InvalidArgumentException
{
    /**
     * @param  class-string<Throwable>|null  $causedBy
     */
    private function __construct(
        string $message,
        public readonly ?PeriodActivityRule $rule,
        public readonly ?string $activityId = null,
        public readonly ?string $causedBy = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }

    public static function breaking(PeriodActivityRule $rule): self
    {
        return new self(sprintf('A period activity breaks a rule: %s.', $rule->value), $rule);
    }

    /** What went wrong while that activity was built, told with its id */
    public static function in(string $activityId, Throwable $cause): self
    {
        $activityId = ActivityIdentifierRule::stableId($activityId);
        $where = $activityId === null ? 'A period activity' : sprintf('The period activity %s', $activityId);

        return $cause instanceof self && $cause->rule instanceof PeriodActivityRule
            ? new self(sprintf('%s breaks a rule: %s.', $where, $cause->rule->value), $cause->rule, $activityId, previous: $cause)
            : new self(sprintf('%s could not be built: %s.', $where, $cause::class), null, $activityId, $cause::class, $cause);
    }
}
