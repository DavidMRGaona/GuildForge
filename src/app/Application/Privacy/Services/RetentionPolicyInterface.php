<?php

declare(strict_types=1);

namespace App\Application\Privacy\Services;

use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;

/**
 * The retention periods in force (core#1056), as the site chose them on «Privacidad» (the default
 * of each one until it does). What modules and the core read before keeping or erasing personal
 * data; never read the settings row by hand.
 *
 * Two answers that must never be confused:
 * - `null`: the period is switched off, on purpose, by the administration: keep the data, erase nothing.
 * - RetentionPolicyUnavailableException: the policy cannot be read now (database, an untrustworthy
 *   stored value). Stop and erase nothing this time; never fall back to a default. A daily warning
 *   is logged. Only the periods whose key says so can be switched off (RetentionPeriodKey::canBeDisabled()).
 *
 * Read it when the decision is made (each run of a job), not once in a constructor: an
 * administrator may change it at any moment.
 */
interface RetentionPolicyInterface
{
    /**
     * @throws RetentionPolicyUnavailableException
     */
    public function period(RetentionPeriodKey $key): ?RetentionPeriod;

    /**
     * Days after the end (or cancellation) of an activity before its guests are anonymized; null when switched off.
     *
     * @throws RetentionPolicyUnavailableException
     */
    public function guestAnonymization(): ?RetentionPeriod;

    /**
     * Years without activity before an account is warned and then deleted; null when switched off.
     *
     * @throws RetentionPolicyUnavailableException
     */
    public function accountInactivity(): ?RetentionPeriod;

    /**
     * Days before the deletion for inactivity when the warning is sent.
     *
     * @throws RetentionPolicyUnavailableException
     */
    public function inactivityNotice(): RetentionPeriod;

    /**
     * Days a deleted account waits, deactivated, before it is anonymized.
     *
     * @throws RetentionPolicyUnavailableException
     */
    public function deletionGrace(): RetentionPeriod;

    /**
     * Years a former member's record is kept after leaving. Read `period(RetentionPeriodKey::FormerMembers)`
     * instead: this period can be switched off since core#1236 and this method, kept for the modules
     * released before, has no way to say so. While it is on both answer the same; while it is off this
     * one throws with the reason `switched_off` (nothing is logged) and period() answers `null`.
     *
     * @throws RetentionPolicyUnavailableException also when the period is switched off
     */
    public function formerMembers(): RetentionPeriod;
}
