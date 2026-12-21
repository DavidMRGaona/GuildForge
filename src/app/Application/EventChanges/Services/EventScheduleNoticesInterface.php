<?php

declare(strict_types=1);

namespace App\Application\EventChanges\Services;

use App\Domain\EventChanges\EventSchedule;
use Closure;

/**
 * Notices about a changed event (core#1027): when the date, time or place of a published event
 * still to come changes, whoever goes hears it once, a few minutes after the last edit, with what
 * it was and what it is now. An observer of the event model records every change, so any way of
 * editing an event announces by default; nothing happens while impersonating.
 */
interface EventScheduleNoticesInterface
{
    /**
     * Runs $save without announcing what it changes of the event (a minor change, «Guardar sin
     * avisar a quien va»): the change becomes what whoever goes last heard of, so no later notice
     * shows it as «antes → ahora». A notice already waiting from an earlier edit still goes out,
     * with the event as it is then, the quiet change included. Only this save is quiet.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $save
     * @return TResult
     */
    public function quietly(string $eventId, Closure $save): mixed;

    /**
     * Records that a published event moved from $before to $after: queues the notice for after
     * the wait, or, inside quietly(), takes $after as already heard of.
     */
    public function recordChange(string $eventId, EventSchedule $before, EventSchedule $after): void;
}
