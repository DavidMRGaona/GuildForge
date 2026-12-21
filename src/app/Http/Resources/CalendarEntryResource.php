<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Application\Calendar\DTOs\CalendarChildGroupDTO;
use App\Application\Calendar\DTOs\CalendarEntryDTO;
use App\Application\Calendar\DTOs\CalendarFamiliesDTO;
use App\Application\Calendar\Services\AddToCalendarLinksFactoryInterface;
use App\Application\Services\TimezoneServiceInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property CalendarEntryDTO $resource
 */
final class CalendarEntryResource extends JsonResource
{
    /**
     * Transform the resource into an array for calendar display.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $timezone = app(TimezoneServiceInterface::class);

        return array_merge([
            'id' => $this->resource->id,
            'title' => $this->resource->title,
            'start' => $timezone->iso($this->resource->start),
            'end' => $timezone->iso($this->resource->end),
            'url' => $this->resource->url,
            'sourceType' => $this->resource->sourceType,
            'sourceLabel' => $this->resource->sourceLabel,
            'color' => $this->resource->color->value,
            'calendarLinks' => app(AddToCalendarLinksFactoryInterface::class)->for($this->resource)->toArray(),
        ], $this->resource->details);
    }

    /**
     * The calendar answer: each entry with its parent (`parent`, null when it
     * hangs from nothing the public calendar shows) and the children counted
     * under it in the same answer (`childGroups`). These two keys come last, so
     * no source's details can overwrite them.
     *
     * @param  array<CalendarEntryDTO>  $entries
     * @return list<array<string, mixed>>
     */
    public static function withFamilies(array $entries, CalendarFamiliesDTO $families, Request $request): array
    {
        return array_values(array_map(
            static fn (CalendarEntryDTO $entry): array => [
                ...(new self($entry))->toArray($request),
                'parent' => $families->parentOf($entry)?->toArray(),
                'childGroups' => array_map(
                    static fn (CalendarChildGroupDTO $group): array => $group->toArray(),
                    $families->childGroupsOf($entry),
                ),
            ],
            $entries,
        ));
    }
}
