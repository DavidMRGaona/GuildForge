<?php

declare(strict_types=1);

namespace Tests\Support\SystemErrors;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/**
 * A queued job that always fails, with a message that must never be stored.
 */
final class FailingJob implements ShouldQueue
{
    use Queueable;

    public const string MESSAGE = 'job failed for secret@example.com with token abc123';

    public int $tries = 3;

    public function handle(): never
    {
        throw new RuntimeException(self::MESSAGE);
    }
}
