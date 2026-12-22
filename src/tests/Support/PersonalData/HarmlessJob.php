<?php

declare(strict_types=1);

namespace Tests\Support\PersonalData;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Does nothing: a job for tests that only ask whether one was queued or run.
 */
final class HarmlessJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function handle(): bool
    {
        return true;
    }
}
