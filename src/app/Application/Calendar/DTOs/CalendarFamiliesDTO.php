<?php

declare(strict_types=1);

namespace App\Application\Calendar\DTOs;

/**
 * How the entries of one calendar answer hang from each other: each child's
 * parent (when the public calendar shows it) and, for each parent in the same
 * answer, its children counted per source.
 */
final readonly class CalendarFamiliesDTO
{
    /**
     * @param  array<string, CalendarParentDTO>  $parents  keyed by the child's reference key
     * @param  array<string, list<CalendarChildGroupDTO>>  $childGroups  keyed by the parent's reference key
     */
    public function __construct(
        private array $parents = [],
        private array $childGroups = [],
    ) {}

    public function parentOf(CalendarEntryDTO $entry): ?CalendarParentDTO
    {
        return $this->parents[self::keyOf($entry)] ?? null;
    }

    /**
     * @return list<CalendarChildGroupDTO>
     */
    public function childGroupsOf(CalendarEntryDTO $entry): array
    {
        return $this->childGroups[self::keyOf($entry)] ?? [];
    }

    public static function keyOf(CalendarEntryDTO $entry): string
    {
        return (new CalendarEntryReferenceDTO($entry->sourceType, $entry->id))->key();
    }
}
