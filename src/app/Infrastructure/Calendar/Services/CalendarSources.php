<?php

declare(strict_types=1);

namespace App\Infrastructure\Calendar\Services;

use App\Application\Calendar\Contracts\CalendarEntrySourceInterface;
use App\Application\Calendar\Services\CalendarSourceRegistryInterface;
use App\Infrastructure\Calendar\Sources\EventCalendarSource;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The calendar sources in force: the core's events first, then every class
 * modules registered, built from the container on each call (so none keeps one
 * request's state into another). A class that cannot be built is left out with
 * a warning.
 *
 * @internal Shared by the calendar services of the core.
 */
final readonly class CalendarSources
{
    public function __construct(
        private Container $container,
        private CalendarSourceRegistryInterface $sourceRegistry,
    ) {}

    /**
     * @return array<CalendarEntrySourceInterface>
     */
    public function all(): array
    {
        $sources = [$this->container->make(EventCalendarSource::class)];

        foreach ($this->sourceRegistry->all() as $sourceClass) {
            try {
                $sources[] = $this->container->make($sourceClass);
            } catch (Throwable $exception) {
                Log::warning('[CalendarAggregatorService] Failed to resolve calendar source', [
                    'source' => $sourceClass,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return $sources;
    }

    /**
     * The first source of the given type, or null when none answers it.
     */
    public function find(string $sourceType): ?CalendarEntrySourceInterface
    {
        foreach ($this->all() as $source) {
            if ($this->typeOf($source) === $sourceType) {
                return $source;
            }
        }

        return null;
    }

    /**
     * The source's type, or 'unknown' when asking for it throws.
     */
    public function typeOf(CalendarEntrySourceInterface $source): string
    {
        try {
            return $source->sourceType();
        } catch (Throwable) {
            return 'unknown';
        }
    }
}
