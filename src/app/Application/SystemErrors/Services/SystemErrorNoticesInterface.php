<?php

declare(strict_types=1);

namespace App\Application\SystemErrors\Services;

use App\Application\SystemErrors\DTOs\SystemErrorSweepDTO;

/**
 * Tells whoever holds SystemErrorsInterface::PERMISSION about server errors (core#955). The request
 * or job that failed only writes the fingerprint; these run from the scheduler.
 */
interface SystemErrorNoticesInterface
{
    /**
     * New errors and resolved ones that came back, one notice each, up to
     * SystemErrorRules::NOTICES_PER_HOUR within an hour; past it, a single «many new errors» notice
     * for the rest of that hour. Each error is told once even if two sweeps overlap.
     */
    public function sendPending(): SystemErrorSweepDTO;

    /**
     * One notice with the open errors that happened again since the previous summary, and how many
     * times. Nothing is sent when none did. Returns how many errors it lists.
     */
    public function sendSummary(): int;
}
