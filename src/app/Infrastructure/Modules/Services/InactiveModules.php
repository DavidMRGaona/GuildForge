<?php

declare(strict_types=1);

namespace App\Infrastructure\Modules\Services;

use App\Application\Modules\DTOs\ModulesNotRunningDTO;
use App\Application\Modules\DTOs\RejectedModuleDTO;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Modules\ModuleLoader;

/**
 * Installed modules (they ran their migrations) that are disabled or refused as incompatible
 * (core#1055). A module only discovered, never installed, has no tables and is left out.
 */
final readonly class InactiveModules implements InactiveModulesInterface
{
    public function __construct(
        private ModuleRepositoryInterface $modules,
        private EnabledModulesResolverInterface $enabled,
        private ModuleLoader $loader,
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

        foreach ($this->modules->all()->all() as $module) {
            $name = $module->name()->value;

            if ($module->isEnabled() && ! in_array($name, $rejected, true)) {
                if (! $this->loader->isLoaded($name)) {
                    $broken[] = $name;
                }
            } elseif ($module->installedAt() !== null) {
                $inactive[] = $name;
            }
        }

        sort($inactive, SORT_STRING);
        sort($broken, SORT_STRING);

        return new ModulesNotRunningDTO($inactive, $broken);
    }
}
