<?php

declare(strict_types=1);

namespace App\Infrastructure\Modules\Services;

use App\Application\Modules\DTOs\ModulesNotRunningDTO;
use App\Application\Modules\DTOs\RejectedModuleDTO;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\Modules\Services\UninstalledModulesInterface;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Modules\ModuleLoader;

/**
 * Installed modules (they ran their migrations) that are disabled or refused as incompatible
 * (core#1055), and the ones uninstalled that left data behind (core#1070). A module only discovered,
 * never installed, has no tables and is left out, unless an earlier installation left some.
 */
final readonly class InactiveModules implements InactiveModulesInterface
{
    public function __construct(
        private ModuleRepositoryInterface $modules,
        private EnabledModulesResolverInterface $enabled,
        private ModuleLoader $loader,
        private UninstalledModulesInterface $uninstalled,
    ) {}

    public function names(): array
    {
        return $this->read()->inactive;
    }

    public function read(): ModulesNotRunningDTO
    {
        $rejected = array_map(static fn (RejectedModuleDTO $module): string => $module->name, $this->enabled->rejected());
        $inactive = [];
        $broken = [];

        // The notes before and after the modules: one uninstalled in between is in the second reading,
        // one turned on in between is in the first, so none is ever missing from both lists
        $before = $this->uninstalled->labels();
        $modules = $this->modules->all()->all();
        $uninstalled = [...$before, ...$this->uninstalled->labels()];

        foreach ($modules as $module) {
            $name = $module->name()->value;

            // Installed again: its row says how it is, and it is never named twice
            if ($module->isEnabled() || $module->installedAt() !== null) {
                unset($uninstalled[$name]);
            }

            if ($module->isEnabled() && ! in_array($name, $rejected, true)) {
                if (! $this->loader->isLoaded($name)) {
                    $broken[] = $name;
                }
            } elseif ($module->installedAt() !== null) {
                $inactive[] = $name;
            }
        }

        $uninstalled = array_values($uninstalled);
        $inactive = [...$inactive, ...$uninstalled];
        sort($inactive, SORT_STRING);
        sort($broken, SORT_STRING);
        sort($uninstalled, SORT_STRING);

        return new ModulesNotRunningDTO($inactive, $broken, $uninstalled);
    }
}
