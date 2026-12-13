<?php

declare(strict_types=1);

namespace App\Application\Messaging\DTOs;

/**
 * Entries asked for by number: older ones, or what came after a number.
 */
final readonly class EntryPageDTO
{
    /**
     * @param  list<EntryDTO>  $entries  in order, oldest first
     */
    public function __construct(
        public array $entries,
        /** There are older entries than the first one given */
        public bool $hasOlder,
        public int $lastNumber,
    ) {}

    /**
     * @return array{entries: list<array<string, mixed>>, hasOlder: bool, lastNumber: int}
     */
    public function toArray(): array
    {
        return [
            'entries' => array_map(static fn (EntryDTO $entry): array => $entry->toArray(), $this->entries),
            'hasOlder' => $this->hasOlder,
            'lastNumber' => $this->lastNumber,
        ];
    }
}
