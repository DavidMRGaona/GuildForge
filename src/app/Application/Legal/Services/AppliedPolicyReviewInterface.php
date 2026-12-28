<?php

declare(strict_types=1);

namespace App\Application\Legal\Services;

use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\DTOs\PolicyReviewDTO;
use App\Domain\Legal\Enums\PolicyReviewOutcome;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;

/**
 * Whether the applied privacy policy still fits what the site does (core#1287). What is found is noted, so telling it
 * puts nothing together. The page never changes by any of this: only applying does (AssembledPolicyInterface).
 */
interface AppliedPolicyReviewInterface
{
    /**
     * Puts the policy together, compares it with the applied one and notes what changed. It takes a while: for the queue
     * and the scheduler, never for a web request.
     */
    public function check(): PolicyReviewOutcome;

    /**
     * What is applied now, to give back to `note()`: asked before the policy is put together. Null when the site does not
     * use an assembled one.
     */
    public function applied(): ?string;

    /**
     * Notes what a policy somebody has already put together says of the applied one.
     *
     * @param  string  $applied  what `applied()` answered before it was put together: with another one since, nothing is noted
     */
    public function note(string $applied, PolicyAssemblyDTO $now): PolicyReviewOutcome;

    /**
     * What is noted, read from the table.
     */
    public function status(): PolicyReviewDTO;

    /**
     * Whether there is something nobody has put aside. It reads the settings as every page of the panel does, so it can be
     * asked on each one.
     */
    public function hasNotice(): bool;

    /**
     * Keeps the applied policy: the changes there are stop being a notice until there is another one. Nothing else changes.
     *
     * @param  string  $seen  PolicyReviewDTO::fingerprint() of the changes the person was shown
     * @return bool false when they are not the ones there are now
     *
     * @throws LegalHistoryNotWritableException while impersonating
     */
    public function keep(string $seen, ?string $actorId): bool;
}
