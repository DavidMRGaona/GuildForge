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

    /** @var list<string> */
    private array $commands = [];

    /** @var WeakMap<Throwable, true> */
    private WeakMap $jobAttempts;

    public function __construct(
        private readonly Router $router,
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

    public function commandStarted(string $command): void
    {
        $this->commands[] = $command;
    }

    public function commandEnded(): void
    {
        array_pop($this->commands);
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

        $command = end($this->commands);

        return is_string($command) && $command !== '' ? [self::COMMAND, $command] : null;
    }
}
