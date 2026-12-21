<?php

declare(strict_types=1);

namespace App\Infrastructure\EventChanges\Jobs;

use App\Infrastructure\EventChanges\EventScheduleNoticeDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Sends the notice about a changed event once its wait is over (core#1027). Every edit queues one;
 * only the job of the last edit finds the notice due at its own time, the rest do nothing.
 */
final class NotifyEventScheduleChangeJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /**
     * @param  string  $dueAt  ISO 8601 instant the edit that queued it set the notice due at
     */
    public function __construct(
        public readonly string $eventId,
        public readonly string $dueAt,
    ) {}

    public function handle(EventScheduleNoticeDelivery $delivery): void
    {
        $delivery->deliver($this->eventId, $this->dueAt);
    }
}
