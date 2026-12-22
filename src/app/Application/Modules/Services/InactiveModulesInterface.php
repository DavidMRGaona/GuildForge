<?php

declare(strict_types=1);

namespace App\Application\Modules\Services;

use App\Application\Modules\DTOs\ModulesNotRunningDTO;

/**
 * Installed modules that are not running now (core#1055): disabled, or enabled but refused as
 * incompatible with this core. Their tables are still there, yet nothing of theirs is loaded, so
 * whoever reads every module (the personal data reader) must say they were left out. So must they with
 * a module uninstalled without deleting its data, when it may be about people (core#1070).
 */
interface InactiveModulesInterface
{
    /**
     * Those modules and the ones that should be running and are not (enabled and compatible, but not
     * loaded), from one read. Throws when the modules cannot be read.
     */
    public function read(): ModulesNotRunningDTO;

    /**
     * Module names (for the uninstalled ones, the name people read), sorted. Throws when the modules cannot be read: never an empty list for a failure.
     *
     * @return list<string>
     */
    public function names(): array;
}
