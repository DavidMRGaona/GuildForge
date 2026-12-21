<?php

declare(strict_types=1);

namespace App\Infrastructure\Calendar\Services;

use App\Application\Calendar\Contracts\NamesCalendarChildren;
use App\Application\Calendar\DTOs\CalendarChildGroupDTO;
use App\Application\Calendar\DTOs\CalendarEntryDTO;
use App\Application\Calendar\DTOs\CalendarEntryReferenceDTO;
use App\Application\Calendar\DTOs\CalendarFamiliesDTO;
use App\Application\Calendar\DTOs\CalendarParentDTO;
use App\Application\Calendar\Services\CalendarAggregatorServiceInterface;
use App\Application\Calendar\Services\CalendarFamiliesInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class CalendarFamilies implements CalendarFamiliesInterface
{
    /** A label longer than this is cut: it is one line inside a calendar block. */
    private const int MAX_LABEL_LENGTH = 60;

    /** An icon is a plain name the browser looks up (`dice`, `map-pin`), never markup. */
    private const string ICON_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    public function __construct(
        private CalendarAggregatorServiceInterface $calendar,
        private CalendarSources $sources,
    ) {}

    public function relate(array $entries): CalendarFamiliesDTO
    {
        /** @var array<string, CalendarEntryDTO> $given */
        $given = [];

        foreach ($entries as $entry) {
            $given[CalendarFamiliesDTO::keyOf($entry)] ??= $entry;
        }

        /** @var array<string, CalendarEntryDTO|null> $lookedUp */
        $lookedUp = [];
        /** @var array<string, CalendarParentDTO> $parents */
        $parents = [];
        /** @var array<string, array<string, int>> $counts parent key => child source type => count */
        $counts = [];

        foreach ($given as $childKey => $child) {
            $reference = $child->parent;

            if (! $reference instanceof CalendarEntryReferenceDTO || $reference->key() === $childKey) {
                continue;
            }

            $parentKey = $reference->key();

            if (array_key_exists($parentKey, $given)) {
                $parent = $given[$parentKey];
            } else {
                if (! array_key_exists($parentKey, $lookedUp)) {
                    $lookedUp[$parentKey] = $this->calendar->findEntry($reference->sourceType, $reference->id);
                }

                $parent = $lookedUp[$parentKey];
            }

            // One level only: a parent that hangs from another entry keeps no children
            if (! $parent instanceof CalendarEntryDTO || $parent->parent instanceof CalendarEntryReferenceDTO) {
                continue;
            }

            $parents[$childKey] = new CalendarParentDTO($reference->sourceType, $reference->id, $parent->title, $parent->url);

            if (array_key_exists($parentKey, $given)) {
                $counts[$parentKey][$child->sourceType] = ($counts[$parentKey][$child->sourceType] ?? 0) + 1;
            }
        }

        return new CalendarFamiliesDTO($parents, $this->childGroups($counts));
    }

    /**
     * @param  array<string, array<string, int>>  $counts
     * @return array<string, list<CalendarChildGroupDTO>>
     */
    private function childGroups(array $counts): array
    {
        /** @var array<string, NamesCalendarChildren|null> $namers */
        $namers = [];
        $groups = [];

        foreach ($counts as $parentKey => $countsBySource) {
            foreach ($countsBySource as $sourceType => $count) {
                if (! array_key_exists($sourceType, $namers)) {
                    $source = $this->sources->find($sourceType);
                    $namers[$sourceType] = $source instanceof NamesCalendarChildren ? $source : null;
                }

                $groups[$parentKey][] = $this->childGroup($sourceType, $count, $namers[$sourceType]);
            }
        }

        return $groups;
    }

    private function childGroup(string $sourceType, int $count, ?NamesCalendarChildren $namer): CalendarChildGroupDTO
    {
        $generic = new CalendarChildGroupDTO(
            $sourceType,
            $count,
            trans_choice('calendar.children.generic', $count, ['count' => $count]),
            null,
        );

        if (! $namer instanceof NamesCalendarChildren) {
            return $generic;
        }

        try {
            $label = mb_substr(trim($namer->childrenLabel($count)), 0, self::MAX_LABEL_LENGTH);
            $icon = $namer->childrenIcon();
        } catch (Throwable $exception) {
            Log::warning('[CalendarFamilies] Calendar source failed to name its children', [
                'source' => $namer::class,
                'sourceType' => $sourceType,
                'error' => $exception::class,
            ]);

            return $generic;
        }

        return new CalendarChildGroupDTO(
            $sourceType,
            $count,
            $label !== '' ? $label : $generic->label,
            $icon !== null && preg_match(self::ICON_PATTERN, $icon) === 1 ? $icon : null,
        );
    }
}
