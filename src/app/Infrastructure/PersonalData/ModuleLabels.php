<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData;

use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use Throwable;

/**
 * How the modules a person's data does not cover are named to people (core#1058): by the name the panel
 * shows, or their own when it cannot be read (uninstalled since, for example).
 */
final readonly class ModuleLabels
{
    public function __construct(
        private ModuleRepositoryInterface $modules,
    ) {}

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    public function of(array $names): array
    {
        if ($names === []) {
            return [];
        }

        $labels = [];
        try {
            foreach ($this->modules->all()->all() as $module) {
                $labels[$module->name()->value] = trim($module->displayName());
            }
        } catch (Throwable) {
            // Their own names still tell what is missing
        }

        return array_map(static fn (string $name): string => ($labels[$name] ?? '') !== '' ? $labels[$name] : $name, $names);
    }
}
