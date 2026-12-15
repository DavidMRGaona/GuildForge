<?php

declare(strict_types=1);

namespace App\Application\Modules\Services;

use App\Application\Modules\DTOs\PanelScriptDTO;

/**
 * The scripts modules load in the admin panel (core#946), filled from
 * ModuleServiceProvider::registerPanelScripts() as each module loads.
 */
interface ModulePanelScriptsInterface
{
    /**
     * Replaces the module's scripts. A declaration out of the contract (an entry outside
     * `resources/js/panel/` or not `.ts`, no page) is left out with a warning.
     *
     * @param  list<PanelScriptDTO>  $scripts
     */
    public function register(string $moduleName, array $scripts): void;

    /**
     * The tags of the scripts asked for by any of the page's render-hook scopes (its page class
     * and, on a resource page, its resource class), each once. A script that cannot be loaded (no
     * build, not in the build, an unreadable manifest) is left out with a warning a day; it never
     * throws.
     *
     * @param  array<mixed>  $scopes
     */
    public function tagsFor(array $scopes): string;
}
