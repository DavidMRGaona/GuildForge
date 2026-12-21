<?php

declare(strict_types=1);

namespace App\Infrastructure\Calendar\Services;

use App\Application\Calendar\Contracts\CalendarEntryLookupInterface;
use App\Application\Calendar\Contracts\CalendarEntrySourceInterface;
use App\Application\Calendar\DTOs\CalendarEntryDTO;
use App\Application\Calendar\Services\CalendarAggregatorServiceInterface;
use DateTimeImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class CalendarAggregatorService implements CalendarAggregatorServiceInterface
{
    public function __construct(
        private CalendarSources $sources,
    ) {}

    /**
     * @return array<CalendarEntryDTO>
     */
    public function findByDateRange(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $entries = [];

        foreach ($this->sources->all() as $source) {
            $entries = [...$entries, ...$this->safeFindByDateRange($source, $from, $to)];
        }

        usort($entries, static fn (CalendarEntryDTO $a, CalendarEntryDTO $b): int => $a->start <=> $b->start);

        return $entries;
    }

    public function findEntry(string $sourceType, string $id): ?CalendarEntryDTO
    {
        $source = $this->lookupSource($sourceType);

        if (! $source instanceof CalendarEntryLookupInterface) {
            return null;
        }

        try {
            return $source->findEntry($id);
        } catch (Throwable $exception) {
            Log::warning('[CalendarAggregatorService] Calendar source failed to find an entry', [
                'source' => $source::class,
                'sourceType' => $sourceType,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    public function canFindEntries(string $sourceType): bool
    {
        return $this->lookupSource($sourceType) instanceof CalendarEntryLookupInterface;
    }

    /**
     * The source of the given type when it can find entries by id.
     */
    private function lookupSource(string $sourceType): ?CalendarEntryLookupInterface
    {
        foreach ($this->sources->all() as $source) {
            if ($source instanceof CalendarEntryLookupInterface && $this->sources->typeOf($source) === $sourceType) {
                return $source;
            }
        }

        return null;
    }

    /**
     * @return array<CalendarEntryDTO>
     */
    private function safeFindByDateRange(
        CalendarEntrySourceInterface $source,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
    ): array {
        try {
            return $source->findByDateRange($from, $to);
        } catch (Throwable $exception) {
            Log::warning('[CalendarAggregatorService] Calendar source failed to provide entries', [
                'source' => $source::class,
                'sourceType' => $this->sources->typeOf($source),
                'error' => $exception->getMessage(),
            ]);

            return [];
        }
    }
}
