<?php

declare(strict_types=1);

namespace App\Application\Calendar\Contracts;

/**
 * Optional companion of CalendarEntrySourceInterface for a source whose entries
 * hang from another entry (`CalendarEntryDTO::$parent`): it names them when the
 * calendar counts them inside their parent («2 partidas»). Without it, or when
 * it throws, the core writes a generic «2 actividades» and no icon.
 */
interface NamesCalendarChildren
{
    /**
     * Translated count of this source's entries inside one parent, for `$count` ≥ 1.
     */
    public function childrenLabel(int $count): string;

    /**
     * Icon drawn before the count: one the core knows for meta rows (dice, user,
     * users, monitor, clock, map-pin), or null for none. Anything else falls back
     * to the core's neutral icon; a value that is not a plain name is dropped.
     */
    public function childrenIcon(): ?string;
}
