<?php

declare(strict_types=1);

namespace App\Domain\Analytics\Enums;

/**
 * Who is looking at a page, as usage analytics records it (core#942): never who they are.
 * Every visit and event carries it, so dashboards can be split by it.
 */
enum AnalyticsAudience: string
{
    /** Nobody signed in */
    case Guest = 'guest';
    /** A signed-in account; also what a failing check falls back to */
    case Member = 'member';
    /** An association member */
    case Socio = 'socio';
    /** Somebody who may open the panel (`admin.access`) */
    case Staff = 'staff';
}
