<?php

declare(strict_types=1);

namespace App\Application\Calendar\Services;

use App\Application\Calendar\DTOs\CalendarEntryDTO;
use App\Application\Calendar\DTOs\CalendarFamiliesDTO;

/**
 * Relates the entries of one calendar answer through `CalendarEntryDTO::$parent`.
 *
 * A parent is looked for first among the entries given and then through the
 * public calendar (`CalendarAggregatorServiceInterface::findEntry()`), once per
 * parent, so a child is never told the title of something the calendar does not
 * show. Self references and parents that hang from another entry are ignored.
 * Children are counted only under a parent among the entries given. Never throws
 * because of a source.
 */
interface CalendarFamiliesInterface
{
    /**
     * @param  array<CalendarEntryDTO>  $entries
     */
    public function relate(array $entries): CalendarFamiliesDTO;
}
