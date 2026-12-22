<?php

declare(strict_types=1);

namespace App\Domain\PeriodActivities;

/**
 * What the attendance of an activity is counted from (core#1021), so whoever shows the figure can
 * say how much it is worth. Existing values never change, since consumers store them.
 */
enum AttendanceBasis: string
{
    /** Who came: a check-in, or the players without the no-shows */
    case Actual = 'actual';
    /** Who had a confirmed place: nobody noted who came */
    case ConfirmedRegistrations = 'confirmed_registrations';
    /** The source does not know who attended: there is no figure, not even 0 */
    case Unknown = 'unknown';
}
