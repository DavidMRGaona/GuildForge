<?php

declare(strict_types=1);

namespace App\Application\Modules\Services;

use App\Application\Modules\DTOs\DependencyCheckResultDTO;
use App\Domain\Modules\Collections\ModuleCollection;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Exceptions\ModuleCannotUninstallException;
use App\Domain\Modules\Exceptions\ModuleIncompatibleException;
use App\Domain\Modules\Exceptions\ModuleNotFoundException;
use App\Domain\Modules\ValueObjects\ModuleName;

interface ModuleManagerServiceInterface
{
    /**
     * Discover modules in the modules directory.
     */
    public function discover(): ModuleCollection;

    /**
     * Enable a module by name.
     *
     * @throws ModuleIncompatibleException When this host does not satisfy its module.json
     */
    public function enable(ModuleName $name): Module;

    /**
     * Disable a module by name.
     */
    public function disable(ModuleName $name): Module;

    /**
     * Check dependencies for a module.
     */
    public function checkDependencies(ModuleName $name): DependencyCheckResultDTO;

    /**
     * Get all modules.
     */
    public function all(): ModuleCollection;

    /**
     * Get all enabled modules.
     */
    public function enabled(): ModuleCollection;

    /**
     * Get a module by name.
     */
    public function find(ModuleName $name): ?Module;

    /**
     * Run migrations for a module.
     *
     * @return int The number of migrations run
     */
    public function migrate(ModuleName $name): int;

    /**
     * Run seeders for a module.
     *
     * @return int The number of seeders run
     */
    public function seed(ModuleName $name): int;

    /**
     * Rollback migrations for a module.
     *
     * @param  int  $steps  Number of migrations to rollback
     * @return int The number of migrations rolled back
     */
    public function rollback(ModuleName $name, int $steps = 1): int;

    /**
     * Uninstall a module (delete files, remove from DB).
     *
     * @param  bool  $deleteData  If true, revert migrations to delete module tables. When some are left, or it
     *                            cannot be told, it is noted that the module may leave data (core#1412)
     * @param  bool  $withoutAsking  Run none of its code but those migrations, for a module that ends the process
     *                               when asked (core#1391). What nobody could ask is taken for the worst: it is
     *                               noted that it may leave personal data
     *
     * @throws ModuleNotFoundException
     * @throws ModuleCannotUninstallException
     */
    public function uninstall(ModuleName $name, bool $deleteData = false, bool $withoutAsking = false): void;

    /**
     * Get the effective settings of an enabled module: its release defaults
     * (config/settings.php) with the values saved in the panel on top.
     *
     * @return array<string, mixed>
     */
    public function getSettings(ModuleName $name): array;

    /**
     * Store the values saved in the panel for a module (the whole form state).
     *
     * They are kept apart from the module directory, so module updates keep them;
     * config/settings.php is never written.
     *
     * @param  array<string, mixed>  $settings
     */
    public function updateSettings(ModuleName $name, array $settings): void;

    /**
     * Get modules that depend on the given module.
     */
    public function getDependents(ModuleName $name): ModuleCollection;

    /**
     * Find a module entity by name (string version of find).
     */
    public function findByName(string $name): ?Module;
}
