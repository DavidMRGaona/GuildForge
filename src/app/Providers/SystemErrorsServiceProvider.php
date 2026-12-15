<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\SystemErrors\Services\SystemErrorNoticesInterface;
use App\Application\SystemErrors\Services\SystemErrorRecorderInterface;
use App\Application\SystemErrors\Services\SystemErrorsInterface;
use App\Infrastructure\SystemErrors\DatabaseSystemErrorRecorder;
use App\Infrastructure\SystemErrors\SystemErrorContext;
use App\Infrastructure\SystemErrors\SystemErrorDatabase;
use App\Infrastructure\SystemErrors\SystemErrorNotices;
use App\Infrastructure\SystemErrors\SystemErrors;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Server errors (core#955): the recorder the exception handler calls (bootstrap/app.php), the jobs
 * that fail for good, and where each error happens. Nothing here may throw: whatever fails is left
 * alone and the job or command goes on as it would.
 */
final class SystemErrorsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Singletons: a worker runs many jobs in one process, and the recorder must know when it is
        // already recording
        $this->app->singleton(SystemErrorContext::class);
        $this->app->singleton(SystemErrorDatabase::class);
        $this->app->singleton(SystemErrorRecorderInterface::class, DatabaseSystemErrorRecorder::class);
        $this->app->bind(SystemErrorsInterface::class, SystemErrors::class);
        $this->app->bind(SystemErrorNoticesInterface::class, SystemErrorNotices::class);
    }

    public function boot(): void
    {
        Event::listen(JobProcessing::class, function (JobProcessing $event): void {
            self::quietly(fn () => $this->app->make(SystemErrorContext::class)->jobStarted($event->job->resolveName()));
        });
        Event::listen(JobAttempted::class, function (): void {
            self::quietly(fn () => $this->app->make(SystemErrorContext::class)->jobEnded());
        });
        // Raised before the worker reports the same exception, on every failed attempt
        Event::listen(JobExceptionOccurred::class, function (JobExceptionOccurred $event): void {
            self::quietly(fn () => $this->app->make(SystemErrorContext::class)->jobAttemptFailed($event->exception));
        });
        Event::listen(JobFailed::class, function (JobFailed $event): void {
            self::quietly(function () use ($event): void {
                // The same exceptions the handler leaves out of the log are no errors here either
                if ($this->app->make(ExceptionHandler::class)->shouldReport($event->exception)) {
                    $this->app->make(SystemErrorRecorderInterface::class)->jobFailed($event->exception, $event->job->resolveName());
                }
            });
        });
        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            self::quietly(fn () => $this->app->make(SystemErrorContext::class)->commandStarted((string) $event->command));
        });
        Event::listen(CommandFinished::class, function (): void {
            self::quietly(fn () => $this->app->make(SystemErrorContext::class)->commandEnded());
        });
    }

    private static function quietly(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable) {
            // Knowing where an error happened is never worth failing the job or command
        }
    }
}
