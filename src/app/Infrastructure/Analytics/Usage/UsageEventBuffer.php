<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics\Usage;

use App\Application\Analytics\DTOs\UsageEventDTO;
use Illuminate\Contracts\Bus\Dispatcher;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The usage events a request, a job or a command committed (core#943), sent together once it
 * ends: one queued job per batch. Scoped, released when the application terminates and after each
 * queued job (AnalyticsServiceProvider). A queue that cannot take the job loses the batch with a
 * warning, never the request.
 */
final class UsageEventBuffer
{
    /** Events per job: Umami's batch takes up to 500 */
    public const int BATCH_SIZE = 100;

    /** Most events one request or job keeps: anything past it is dropped */
    public const int MAX_EVENTS = 1000;

    /** @var list<UsageEventDTO> */
    private array $events = [];

    public function __construct(
        private readonly Dispatcher $bus,
        private readonly LoggerInterface $logger,
    ) {}

    public function add(UsageEventDTO $event): void
    {
        if (count($this->events) < self::MAX_EVENTS) {
            $this->events[] = $event;
        }
    }

    public function release(): void
    {
        $events = $this->events;
        $this->events = [];

        foreach (array_chunk($events, self::BATCH_SIZE) as $batch) {
            try {
                $this->bus->dispatch(new SendUsageEventsJob($batch));
            } catch (Throwable $e) {
                $this->logger->warning('Usage events could not be queued; they were dropped', [
                    'events' => count($batch),
                    'exception' => $e::class,
                ]);
            }
        }
    }
}
