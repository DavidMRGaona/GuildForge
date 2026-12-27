<?php

declare(strict_types=1);

namespace App\Application\Modules\Services;

use App\Application\Modules\DTOs\ModuleRemovalWarningsDTO;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Enums\ModuleRemoval;

/**
 * Asks a module what it leaves pending before it is turned off or uninstalled (core#1379), running or
 * not. It never throws: whoever asks goes on either way, and says when it could not be checked.
 */
interface ModuleRemovalWarningsInterface
{
    public function of(Module $module, ModuleRemoval $removal): ModuleRemovalWarningsDTO;
}
