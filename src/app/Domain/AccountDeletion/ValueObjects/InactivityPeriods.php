<?php

declare(strict_types=1);

namespace App\Domain\AccountDeletion\ValueObjects;

use App\Domain\AccountDeletion\AccountDeletionRules;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use DateTimeImmutable;

/**
 * When an account nobody uses is warned and when it may go (core#1060). The inactivity period counts
 * from the last use, never from the warning: how long before it is warned only decides when the mail
 * goes. An account goes when both hold: its period is over, and it was warned with the whole notice.
 *
 * An account the administration deactivated follows the same rules (core#1265): its period counts from the
 * day it was deactivated, or was last kept, and whoever is warned is the administration.
 */
final readonly class InactivityPeriods
{
    public function __construct(
        private RetentionPeriod $inactivity,
        private RetentionPeriod $notice,
    ) {}

    public function toBeWarned(DateTimeImmutable $lastUse, DateTimeImmutable $now): bool
    {
        return $this->inactivity->after($lastUse) <= $this->notice->after($now);
    }

    /** Whether nobody has used it for the whole period, warned or not */
    public function isOver(DateTimeImmutable $lastUse, DateTimeImmutable $now): bool
    {
        return $now >= $this->inactivity->after($lastUse);
    }

    /**
     * The last use of whoever is to be warned now, that moment or any before: for a query. It may leave
     * somebody for the next day around the 29th of February, never the other way round.
     */
    public function warnsWhoeverStoppedBy(DateTimeImmutable $now): DateTimeImmutable
    {
        return $this->inactivity->before($this->notice->after($now));
    }

    /** The last use of whoever has completed the period now, that moment or any before: for a query */
    public function isOverForWhoeverStoppedBy(DateTimeImmutable $now): DateTimeImmutable
    {
        return $this->inactivity->before($now);
    }

    /**
     * The day to tell somebody warned now: the end of the period or, for whoever is warned late (a shorter
     * period, one switched on again, runs that were missed), when the whole notice has passed.
     */
    public function leavesAt(DateTimeImmutable $lastUse, DateTimeImmutable $now): DateTimeImmutable
    {
        return max($this->inactivity->after($lastUse), $this->notice->after($now));
    }

    /**
     * Whether a warning still counts. Not once the account was used, nor when it would not be warned now (a
     * longer period), nor long after the day it named: whoever saw that day go by was not told of another.
     */
    public function stands(DateTimeImmutable $lastUse, InactivityNotice $notice, DateTimeImmutable $now): bool
    {
        return $lastUse < $notice->sentAt
            && $this->toBeWarned($lastUse, $now)
            && $now <= $notice->leavesAt->modify('+'.AccountDeletionRules::INACTIVITY_NOTICE_COUNTS_FOR_DAYS.' days');
    }

    /** The day it was told, the end of the period and the whole notice in force, all of them past */
    public function dayHasCome(DateTimeImmutable $lastUse, InactivityNotice $notice, DateTimeImmutable $now): bool
    {
        return $now >= $notice->leavesAt
            && $this->isOver($lastUse, $now)
            && $now >= $this->notice->after($notice->sentAt);
    }

    /** The earliest day it may go, with the notice given or, without one that counts, with one given now */
    public function earliestEnd(DateTimeImmutable $lastUse, ?InactivityNotice $notice, DateTimeImmutable $now): DateTimeImmutable
    {
        return $notice instanceof InactivityNotice && ! $notice->undelivered && $this->stands($lastUse, $notice, $now)
            ? max($notice->leavesAt, $this->leavesAt($lastUse, $notice->sentAt))
            : $this->leavesAt($lastUse, $now);
    }

    public function mayLeave(DateTimeImmutable $lastUse, InactivityNotice $notice, DateTimeImmutable $now): bool
    {
        return ! $notice->undelivered
            && $this->stands($lastUse, $notice, $now)
            && $this->dayHasCome($lastUse, $notice, $now);
    }
}
