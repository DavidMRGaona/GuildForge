<?php

declare(strict_types=1);

namespace App\Infrastructure\Modules\Services;

use App\Application\Modules\DTOs\RejectedModuleDTO;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;

/**
 * Installed modules (they ran their migrations) that are disabled or refused as incompatible
 * (core#1055). A module only discovered, never installed, has no tables and is left out.
 */
final readonly class InactiveModules implements InactiveModulesInterface
{
    public function __construct(
        private ModuleRepositoryInterface $modules,
        private EnabledModulesResolverInterface $enabled,
    ) {}

    public function names(): array
    {
        $rejected = array_map(static fn (RejectedModuleDTO $module): string => $module->name, $this->enabled->rejected());
        $names = [];

        foreach ($this->modules->all()->all() as $module) {
            if ($module->installedAt() === null) {
                continue;
            }

            $name = $module->name()->value;

            if (! $module->isEnabled() || in_array($name, $rejected, true)) {
                $names[] = $name;
            }
        }

        sort($names, SORT_STRING);

        return $names;
    }
}
