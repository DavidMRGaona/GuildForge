<?php

declare(strict_types=1);

namespace App\Domain\Modules\Enums;

/**
 * How a module is about to stop running (core#1379).
 */
enum ModuleRemoval: string
{
    /** Turned off: everything it keeps stays, waiting for it to be turned on again */
    case Disable = 'disable';

    /** Its files go and its data stays, out of anybody's reach until it is installed again */
    case UninstallKeepingData = 'uninstall_keeping_data';

    /** Its data goes too, for good */
    case UninstallDeletingData = 'uninstall_deleting_data';
}
