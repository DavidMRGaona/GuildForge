<?php

declare(strict_types=1);

namespace App\Infrastructure\SystemErrors;

use Illuminate\Routing\Router;
use Throwable;
use WeakMap;

/**
 * Where a server error happens (core#955), by name only: the job running, the route of the request
 * or the console command. Never a URL, a parameter or an argument.
 *
 * Jobs are pushed on JobProcessing and popped on JobAttempted, which the worker and the sync queue
 * both raise in a `finally`. The command is the one `artisan` was started with, read from its command
 * line (first argument only): events around commands are skipped when Artisan::call() throws, and the
 * scheduler starts each command in a process of its own.
 *
 * Also remembers the exceptions of failed job attempts, which the worker reports on every attempt:
 * the recorder leaves those reports out and counts the job once, when it fails for good. A singleton,
 * since a worker runs many jobs in one process.
 */
final class SystemErrorContext
{
    public const string ROUTE = 'route';

    public const string JOB = 'job';

    public const string COMMAND = 'command';

    /** @var list<string> */
    private array $jobs = [];

    /** @var WeakMap<Throwable, true> */
    private WeakMap $jobAttempts;

    /**
     * @param  string  $sapi  PHP_SAPI; outside the command line `argv` comes from the query string
     */
    public function __construct(
        private readonly Router $router,
        private readonly string $sapi = PHP_SAPI,
    ) {
        $this->jobAttempts = new WeakMap;
    }

    public function jobStarted(string $job): void
    {
        $this->jobs[] = $job;
    }

    public function jobEnded(): void
    {
        array_pop($this->jobs);
    }

    public function jobAttemptFailed(Throwable $exception): void
    {
        $this->jobAttempts[$exception] = true;
    }

    public function isJobAttempt(Throwable $exception): bool
    {
        return isset($this->jobAttempts[$exception]);
    }

    /**
     * @return array{0: string, 1: string}|null type and name
     */
    public function current(): ?array
    {
        $job = end($this->jobs);
        if (is_string($job) && $job !== '') {
            return [self::JOB, $job];
        }

        $route = $this->router->current();
        if ($route !== null) {
            $name = $route->getName();

            return [self::ROUTE, is_string($name) && $name !== '' ? $name : $route->uri()];
        }

        $command = $this->command();

        return $command !== null ? [self::COMMAND, $command] : null;
    }

    private function command(): ?string
    {
        if ($this->sapi !== 'cli') {
            return null;
        }

        $argv = $_SERVER['argv'] ?? null;
        if (! is_array($argv) || ! is_string($argv[0] ?? null) || basename($argv[0]) !== 'artisan') {
            return null;
        }

        foreach (array_slice($argv, 1) as $argument) {
            // Options come before the command name at times (`artisan --env=x name`)
            if (is_string($argument) && $argument !== '' && ! str_starts_with($argument, '-')) {
                return preg_match('/\A[A-Za-z0-9:_-]+\z/', $argument) === 1 ? $argument : null;
            }
        }

        return null;
    }
}
