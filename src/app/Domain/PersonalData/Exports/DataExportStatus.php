<?php

declare(strict_types=1);

namespace App\Domain\PersonalData\Exports;

/**
 * Where a copy of somebody's data stands (core#1058). `Failed` never counts for the one copy a day.
 */
enum DataExportStatus: string
{
    case Pending = 'pending';
    case Ready = 'ready';
    case Failed = 'failed';
}
