<?php

declare(strict_types=1);

namespace App\Domain\EventChanges;

/**
 * What of an event, when it changes, is announced to whoever goes (core#1027): when and where.
 * The case order is the order a notice lists them in.
 */
enum EventScheduleField: string
{
    case Start = 'start';
    case End = 'end';
    case Location = 'location';
}
