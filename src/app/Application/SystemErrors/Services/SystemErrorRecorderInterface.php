<?php

declare(strict_types=1);

namespace App\Application\SystemErrors\Services;

use Throwable;

/**
 * Keeps server errors grouped by fingerprint (core#955): class, module, file and line, where it
 * happened (named route, job class or command), how many times, first and last time. Never the
 * message, the trace, the request, the session or the account.
 *
 * It writes through a connection of its own, outside the request's transaction and outside the
 * impersonation's safety net, so an error that undoes its transaction is still kept. It never
 * throws: what cannot be written leaves one line in the log, without the exception's message.
 */
interface SystemErrorRecorderInterface
{
    /**
     * An exception the application reported (the exception handler, report()). Exceptions that are
     * not errors (validation, 404, 403, authentication...) never get here. The worker's own report of
     * a failed job attempt is left out: the job counts once, when it fails for good (jobFailed()).
     */
    public function reported(Throwable $exception): void;

    /**
     * A queued job that failed for good, once per failure whatever its attempts.
     */
    public function jobFailed(Throwable $exception, string $job): void;
}
