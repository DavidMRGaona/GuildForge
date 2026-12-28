<?php

declare(strict_types=1);

namespace App\Infrastructure\Modules\Services;

use App\Application\Authorization\Services\PermissionSyncRunnerInterface;
use App\Application\Legal\Services\KeptPolicyPiecesInterface;
use App\Application\Legal\Services\PolicyPiecesKeepRunnerInterface;
use App\Application\Modules\DTOs\DependencyCheckResultDTO;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Application\Modules\Services\ModuleChangeWindowInterface;
use App\Application\Modules\Services\ModuleCompatibilityServiceInterface;
use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Application\Modules\Services\ModuleSettingsStoreInterface;
use App\Application\Modules\Services\UninstalledModulesInterface;
use App\Domain\Modules\Collections\ModuleCollection;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Enums\ModuleStatus;
use App\Domain\Modules\Events\ModuleDisabled;
use App\Domain\Modules\Events\ModuleDiscovered;
use App\Domain\Modules\Events\ModuleEnabled;
use App\Domain\Modules\Events\ModuleUninstalled;
use App\Domain\Modules\Exceptions\ModuleAlreadyDisabledException;
use App\Domain\Modules\Exceptions\ModuleAlreadyEnabledException;
use App\Domain\Modules\Exceptions\ModuleCannotUninstallException;
use App\Domain\Modules\Exceptions\ModuleDependencyException;
use App\Domain\Modules\Exceptions\ModuleIncompatibleException;
use App\Domain\Modules\Exceptions\ModuleNotFoundException;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\ValueObjects\ModuleId;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Domain\Modules\ValueObjects\ModuleRequirements;
use App\Domain\Modules\ValueObjects\ModuleVersion;
use DateTimeImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

final readonly class ModuleManagerService implements ModuleManagerServiceInterface
{
    public function __construct(
        private ModuleRepositoryInterface $repository,
        private ModuleDiscoveryService $discoveryService,
        private ModuleDependencyResolver $dependencyResolver,
        private ModuleMigrationRunner $migrationRunner,
        private ModuleSeederRunner $seederRunner,
        private Dispatcher $events,
        private ModuleCompatibilityServiceInterface $compatibility,
        private EnabledModulesResolverInterface $resolver,
        private ModuleSettingsStoreInterface $settingsStore,
        private PermissionSyncRunnerInterface $permissionSync,
        private ModuleChangeWindowInterface $changeWindow,
        private UninstalledModulesInterface $uninstalled,
        private KeptPolicyPiecesInterface $keptPieces,
        private PolicyPiecesKeepRunnerInterface $piecesKeeper,
        private ModulePathResolver $paths = new ModulePathResolver,
    ) {}

    /**
     * Queue workers wait while it runs: it may record a new version of an enabled module (core#624)
     */
    public function discover(): ModuleCollection
    {
        return $this->changeWindow->run(fn (): ModuleCollection => $this->discoverModules());
    }

    private function discoverModules(): ModuleCollection
    {
        $manifests = $this->discoveryService->discover();
        $discovered = new ModuleCollection;
        $changed = [];

        foreach ($manifests as $manifest) {
            $moduleName = new ModuleName($manifest->name);
            $modulesPath = config('modules.path', base_path('modules'));

            // Check if module already exists in database
            if ($this->repository->exists($moduleName)) {
                // Get existing module and sync version from manifest
                $existing = $this->repository->findByName($moduleName);
                if ($existing instanceof Module) {
                    $needsSave = false;

                    // Sync path: re-saving resolves stale relative paths via path()
                    $expectedPath = $modulesPath.'/'.$manifest->name;
                    if ($existing->path() !== $expectedPath) {
                        $needsSave = true;
                    }

                    // Sync displayName and description from manifest
                    $manifestDisplayName = $manifest->displayName ?? $this->studlyCase($manifest->name);
                    if ($existing->displayName() !== $manifestDisplayName) {
                        $existing->updateDisplayName($manifestDisplayName);
                        $needsSave = true;
                    }

                    $manifestDescription = $manifest->description ?? '';
                    if ($existing->description() !== $manifestDescription) {
                        $existing->updateDescription($manifestDescription);
                        $needsSave = true;
                    }

                    $manifestRequirements = ModuleRequirements::fromManifest($manifest->requires ?? []);
                    if (! $existing->requirements()->equals($manifestRequirements)) {
                        $existing->updateRequirements($manifestRequirements);
                        $needsSave = true;
                    }

                    $manifestAuthor = $manifest->author ?? '';
                    $manifestDependencies = array_values(array_filter($manifest->dependencies ?? [], is_string(...)));
                    if ($existing->namespace() !== $manifest->namespace
                        || $existing->provider() !== $manifest->provider
                        || $existing->author() !== $manifestAuthor
                        || $existing->dependencies() !== $manifestDependencies) {
                        $existing->updateManifestMetadata($manifest->namespace, $manifest->provider, $manifestAuthor, $manifestDependencies);
                        $needsSave = true;
                    }

                    $manifestOwner = $manifest->repositoryOwner();
                    $manifestRepo = $manifest->repositoryName();
                    if ($manifestOwner !== null && $manifestRepo !== null
                        && ($existing->sourceOwner() !== $manifestOwner || $existing->sourceRepo() !== $manifestRepo)) {
                        $existing->updateSourceInfo($manifestOwner, $manifestRepo);
                        $needsSave = true;
                    }

                    $manifestVersion = ModuleVersion::fromString($manifest->version);
                    if (! $existing->version()->isEqualTo($manifestVersion)) {
                        $previousVersion = $existing->version()->value();

                        if ($existing->isEnabled() || $existing->isInstalled()) {
                            $changed[] = $moduleName->value;
                        }

                        $existing->updateVersion($manifestVersion);
                        $needsSave = true;

                        // Run pending migrations and seeders for enabled+installed modules, unless
                        // the new version is not compatible: they may reference its classes
                        if ($existing->isEnabled() && $existing->isInstalled()) {
                            $compatibility = $this->compatibility->checkInstalled($moduleName);

                            if (! $compatibility->isCompatible()) {
                                Log::warning("Not migrating module {$moduleName->value}: it is not compatible with this site", [
                                    'version' => $manifestVersion->value(),
                                    'reasons' => $compatibility->summary(),
                                ]);
                            } else {
                                // Before the migrations, which may grant a new permission to a role
                                $this->permissionSync->sync();

                                try {
                                    $this->migrationRunner->run($existing);
                                    $this->seederRunner->run($existing);
                                } catch (\Throwable $e) {
                                    Log::warning("Failed to run migrations/seeders after version change for module {$moduleName->value}", [
                                        'previous_version' => $previousVersion,
                                        'new_version' => $manifestVersion->value(),
                                        'error' => $e->getMessage(),
                                    ]);
                                }
                            }
                        }

                        Log::info("Module {$moduleName->value} version synced", [
                            'from' => $previousVersion,
                            'to' => $manifestVersion->value(),
                        ]);
                    }

                    if ($needsSave) {
                        $this->repository->save($existing);
                    }

                    $discovered->add($existing);
                }

                continue;
            }

            // Compute display_name from manifest
            $displayName = $manifest->displayName ?? $this->studlyCase($manifest->name);

            // Create new module from manifest
            $module = new Module(
                id: ModuleId::generate(),
                name: $moduleName,
                displayName: $displayName,
                description: $manifest->description ?? '',
                version: ModuleVersion::fromString($manifest->version),
                author: $manifest->author ?? '',
                requirements: ModuleRequirements::fromManifest($manifest->requires ?? []),
                status: ModuleStatus::Disabled,
                createdAt: new DateTimeImmutable,
                updatedAt: new DateTimeImmutable,
                namespace: $manifest->namespace,
                provider: $manifest->provider,
                path: $modulesPath.'/'.$manifest->name,
                dependencies: array_values(array_filter($manifest->dependencies ?? [], is_string(...))),
                sourceOwner: $manifest->repositoryOwner(),
                sourceRepo: $manifest->repositoryName(),
            );

            $this->repository->save($module);
            $discovered->add($module);

            // Dispatch event
            $this->events->dispatch(new ModuleDiscovered(
                $module->id()->value,
                $module->name()->value,
                $module->version()->value(),
            ));
        }

        // Files replaced without an update of the panel (a deployment): what is kept of the privacy policy
        // follows the new version now, or it would count as that of an older one until the daily review
        foreach ($changed as $name) {
            $this->piecesKeeper->keep($name);
        }

        return $discovered;
    }

    /**
     * Queue workers wait while it runs: the module is booted here to run its seeders, so its
     * listeners may queue jobs before it is saved as enabled (core#624)
     */
    public function enable(ModuleName $name): Module
    {
        return $this->changeWindow->run(fn (): Module => $this->enableModule($name));
    }

    private function enableModule(ModuleName $name): Module
    {
        $module = $this->repository->findByName($name);

        if (! $module instanceof Module) {
            throw ModuleNotFoundException::withName($name->value);
        }

        if ($module->isEnabled()) {
            throw ModuleAlreadyEnabledException::withName($name->value);
        }

        // Before dependencies and migrations: an incompatible module's code must never run
        $compatibility = $this->compatibility->checkInstalled($name);
        if (! $compatibility->isCompatible()) {
            throw ModuleIncompatibleException::forModule($name->value, $module->version()->value(), $compatibility);
        }

        // Check dependencies
        $depCheck = $this->checkDependencies($name);
        if ($depCheck->hasErrors()) {
            throw ModuleDependencyException::missingDependency(
                $name->value,
                $this->getFirstMissingDependency($depCheck)
            );
        }

        // Run migrations only if the module has not been installed yet
        // This prevents re-running migrations when enabling a previously disabled module
        if (! $module->isInstalled()) {
            try {
                $this->migrate($name);
                $this->seederRunner->run($module, enabling: true);
                $module->markInstalled();
            } catch (ModuleNotFoundException) {
                // Module directory doesn't exist yet, that's okay
                // Still mark as installed since there are no migrations to run
                $module->markInstalled();
            }
        } else {
            // Each seeder runs once: only those a version brought while the module was disabled,
            // which were left pending then
            try {
                $this->seederRunner->run($module, enabling: true);
            } catch (ModuleNotFoundException) {
                // No module directory, so no seeders
            }
        }

        // Enable the module
        $module->enable();
        $this->repository->save($module);

        // If it had been uninstalled keeping its data, it answers for it again. A note left behind is
        // harmless (an installed module is never named by it), so it never stops the module
        try {
            $this->uninstalled->forget($module->name());
        } catch (\Throwable $e) {
            report($e);
        }

        $this->resolver->reset();

        // Dispatch event
        $this->events->dispatch(new ModuleEnabled(
            $module->id()->value,
            $module->name()->value,
        ));

        return $module;
    }

    public function disable(ModuleName $name): Module
    {
        return $this->changeWindow->run(fn (): Module => $this->disableModule($name));
    }

    private function disableModule(ModuleName $name): Module
    {
        $module = $this->repository->findByName($name);

        if (! $module instanceof Module) {
            throw ModuleNotFoundException::withName($name->value);
        }

        if ($module->isDisabled()) {
            throw ModuleAlreadyDisabledException::withName($name->value);
        }

        // Check if other enabled modules depend on this one
        $allModules = $this->repository->all()->all();
        $dependents = $this->dependencyResolver->getDependents($module, $allModules);
        $enabledDependents = [];

        foreach ($dependents as $dependent) {
            if ($dependent->isEnabled()) {
                $enabledDependents[] = $dependent->name()->value;
            }
        }

        if ($enabledDependents !== []) {
            throw ModuleDependencyException::dependentModulesExist($name->value, $enabledDependents);
        }

        // Disable the module
        $module->disable();
        $this->repository->save($module);

        // Dispatch event
        $this->events->dispatch(new ModuleDisabled(
            $module->id()->value,
            $module->name()->value,
        ));

        return $module;
    }

    public function checkDependencies(ModuleName $name): DependencyCheckResultDTO
    {
        $module = $this->repository->findByName($name);

        if (! $module instanceof Module) {
            throw ModuleNotFoundException::withName($name->value);
        }

        $allModules = $this->repository->all()->all();

        // Get required modules from both requirements and dependencies
        $requiredModules = $module->requirements()->requiredModules();
        $simpleDependencies = $module->dependencies();

        // Merge both dependency sources
        $allRequirements = array_unique(array_merge($requiredModules, $simpleDependencies));

        if ($allRequirements === []) {
            return new DependencyCheckResultDTO(satisfied: true);
        }

        $missing = [];
        $versionMismatch = [];

        // Build a map of available modules
        $availableModules = [];
        foreach ($allModules as $m) {
            $availableModules[$m->name()->value] = $m;
        }

        foreach ($allRequirements as $requirement) {
            $moduleName = $this->extractModuleName($requirement);
            $versionConstraint = $this->extractVersionConstraint($requirement);

            if (! isset($availableModules[$moduleName])) {
                $missing[] = $moduleName;

                continue;
            }

            // Check if module is enabled
            $requiredModule = $availableModules[$moduleName];
            if (! $requiredModule->isEnabled()) {
                $missing[] = $moduleName;

                continue;
            }

            // Check version constraint if specified
            if ($versionConstraint !== null) {
                if (! $requiredModule->version()->satisfies($versionConstraint)) {
                    $versionMismatch[$moduleName] = [
                        'required' => $versionConstraint,
                        'current' => $requiredModule->version()->value(),
                    ];
                }
            }
        }

        $satisfied = $missing === [] && $versionMismatch === [];

        return new DependencyCheckResultDTO(
            satisfied: $satisfied,
            missing: $missing,
            versionMismatch: $versionMismatch,
        );
    }

    public function all(): ModuleCollection
    {
        return $this->repository->all();
    }

    public function enabled(): ModuleCollection
    {
        return $this->repository->enabled();
    }

    public function find(ModuleName $name): ?Module
    {
        return $this->repository->findByName($name);
    }

    public function migrate(ModuleName $name): int
    {
        $module = $this->repository->findByName($name);

        if (! $module instanceof Module) {
            throw ModuleNotFoundException::withName($name->value);
        }

        return $this->migrationRunner->run($module);
    }

    public function seed(ModuleName $name): int
    {
        $module = $this->repository->findByName($name);

        if (! $module instanceof Module) {
            throw ModuleNotFoundException::withName($name->value);
        }

        return $this->seederRunner->run($module);
    }

    public function rollback(ModuleName $name, int $steps = 1): int
    {
        $module = $this->repository->findByName($name);

        if (! $module instanceof Module) {
            throw ModuleNotFoundException::withName($name->value);
        }

        return $this->migrationRunner->rollback($module, $steps);
    }

    public function uninstall(ModuleName $name, bool $deleteData = false, bool $withoutAsking = false): void
    {
        $this->changeWindow->run(function () use ($name, $deleteData, $withoutAsking): void {
            $this->uninstallModule($name, $deleteData, $withoutAsking);
        });
    }

    private function uninstallModule(ModuleName $name, bool $deleteData, bool $withoutAsking): void
    {
        $module = $this->repository->findByName($name);

        if (! $module instanceof Module) {
            throw ModuleNotFoundException::withName($name->value);
        }

        // Check if other enabled modules depend on this one
        $dependents = $this->getDependents($name);
        $enabledDependents = [];

        foreach ($dependents->all() as $dependent) {
            if ($dependent->isEnabled()) {
                $enabledDependents[] = $dependent->name()->value;
            }
        }

        if ($enabledDependents !== []) {
            throw ModuleCannotUninstallException::hasDependents($name->value, $enabledDependents);
        }

        // Before anything is touched: whether it could be noted down what the module leaves behind, and
        // whether it leaves something, which nobody could tell once its files are gone (core#1070). Nor
        // could anybody read then what it says in the privacy policy (core#1288)
        try {
            $this->uninstalled->labels();
            $this->uninstalled->versions();
            $this->keptPieces->assertAvailable();
            $leavesData = ! $deleteData && $this->uninstalled->mayLeavePersonalData($module, $withoutAsking);
        } catch (\Throwable $e) {
            report($e);

            throw ModuleCannotUninstallException::notesUnreadable();
        }

        // Two lines, so one cut short in the middle is known by the second one missing (core#1391)
        $context = [
            'module' => $name->value,
            'version' => $module->version()->value(),
            'delete_data' => $deleteData,
            'asked' => ! $withoutAsking,
            'actor_id' => Auth::id(),
        ];
        Log::info('Uninstalling a module', $context);

        // The last chance to read it. One that cannot be read, or is not asked, keeps the copy it had
        if ($leavesData && ! $withoutAsking) {
            $this->piecesKeeper->keep($name->value);
        }

        $dataVersion = $leavesData ? $this->versionOfItsData($module) : null;

        // Disable if enabled
        if ($module->isEnabled()) {
            $module->disable();
            $this->repository->save($module);
        }

        // Rollback migrations only if deleteData is true
        if ($deleteData) {
            // A failure stops the uninstall with the module still installed (disabled), so nobody
            // is told its data is gone when tables are left, and it can be tried again
            try {
                $this->migrationRunner->rollbackAll($module);
            } catch (\Throwable $e) {
                Log::error("Failed to rollback migrations for module {$name->value}: {$e->getMessage()}");

                throw ModuleCannotUninstallException::deletionFailed($name->value, "its migrations could not be undone ({$e->getMessage()})");
            }

            // Its files may not bring every migration that ran: an earlier version had others, or an uninstall
            // cut short deleted some. Whatever it says it keeps, nobody is told that tables still there are gone
            $leavesData = $this->mayHaveTables($module);
            $dataVersion = $leavesData ? $this->versionOfItsData($module) : null;

            // The seeded data is gone with the tables: a reinstall must seed again
            $this->seederRunner->forget($name);

            // So are the panel settings; kept otherwise, so a reinstall gets them back
            $this->settingsStore->forget($name->value);
        }

        // Store version for event before deleting
        $version = $module->version()->value();

        // Delete module files
        try {
            $modulePath = $this->paths->resolve($module);
        } catch (ModuleNotFoundException) {
            // Its files are already gone: only the database row is left to delete
            $modulePath = null;
        }

        if ($modulePath !== null) {
            // Of a linked folder only the link is the site's: what it leads to stays. Whether it is gone is
            // looked up, since deleting a folder says so also when something in it could not be deleted
            is_link($modulePath) ? File::delete($modulePath) : File::deleteDirectory($modulePath);
            clearstatcache(true, $modulePath);

            if (is_link($modulePath) || is_dir($modulePath)) {
                throw ModuleCannotUninstallException::deletionFailed($name->value, 'Failed to delete module directory');
            }
        }

        // Delete from database, in the same step that notes down what it leaves behind: until then
        // the module is still listed as installed, so its data is never left without a name
        $noted = DB::transaction(function () use ($module, $leavesData, $dataVersion): bool {
            if ($leavesData) {
                $this->uninstalled->remember($module, $dataVersion);
            } else {
                $this->uninstalled->forget($module->name());
            }

            $this->repository->delete($module);

            // What it said in the privacy policy stays exactly while it is noted that it may have left data
            // (core#1288). After the row, which whoever keeps a text locks: none is written behind this
            $noted = array_key_exists($module->name()->value, $this->uninstalled->labels());

            if (! $noted) {
                $this->keptPieces->forget($module->name()->value);
            }

            return $noted;
        });

        Log::info('Module uninstalled', [...$context, 'noted' => $noted]);

        // Dispatch event
        $this->events->dispatch(new ModuleUninstalled(
            $name->value,
            $version,
        ));
    }

    /** Said too when it cannot be told */
    private function mayHaveTables(Module $module): bool
    {
        try {
            $known = array_map(static fn (Module $other): string => $other->name()->value, array_values($this->repository->all()->all()));

            return $this->migrationRunner->hasTables($module, [...$known, ...array_keys($this->uninstalled->labels())]);
        } catch (\Throwable $e) {
            report($e);

            return true;
        }
    }

    /**
     * Whose data an uninstall leaves: that of the version installed or, when it cannot run here, that of the
     * last one that did. A module put back and never turned on again leaves what was noted the first time.
     */
    private function versionOfItsData(Module $module): ?string
    {
        $name = $module->name()->value;

        if (! $module->isEnabled() && ! $module->isInstalled()) {
            return $this->uninstalled->versions()[$name] ?? null;
        }

        $kept = $this->keptPieces->read([$name])->texts[$name] ?? null;

        return (new ModuleDataVersion($this->compatibility))->of($module, $kept?->ranVersion);
    }

    public function getSettings(ModuleName $name): array
    {
        $module = $this->repository->findByName($name);

        if (! $module instanceof Module) {
            throw ModuleNotFoundException::withName($name->value);
        }

        $settingsKey = "modules.settings.{$name->value}";

        return config($settingsKey, []);
    }

    public function updateSettings(ModuleName $name, array $settings): void
    {
        $module = $this->repository->findByName($name);

        if (! $module instanceof Module) {
            throw ModuleNotFoundException::withName($name->value);
        }

        // Filament 4+ hands enum-backed fields over as enum instances; the store keeps scalars
        array_walk_recursive($settings, static function (mixed &$value): void {
            if ($value instanceof \BackedEnum) {
                $value = $value->value;
            }
        });

        // Never written into config/settings.php: that file holds the release defaults and
        // is replaced with the module directory on every update
        $this->settingsStore->store($name->value, $settings);

        // The current request sees what the next one will
        config()->set("modules.settings.{$name->value}", $this->settingsStore->effective($name->value, $this->settingsPath($module)));
    }

    public function getDependents(ModuleName $name): ModuleCollection
    {
        $module = $this->repository->findByName($name);

        if (! $module instanceof Module) {
            throw ModuleNotFoundException::withName($name->value);
        }

        $allModules = $this->repository->all()->all();

        return new ModuleCollection(
            ...$this->dependencyResolver->getDependents($module, $allModules)
        );
    }

    public function findByName(string $name): ?Module
    {
        return $this->repository->findByName(new ModuleName($name));
    }

    /**
     * Convert kebab-case to StudlyCase.
     */
    private function studlyCase(string $value): string
    {
        return str_replace(' ', '', ucwords(str_replace('-', ' ', $value)));
    }

    /**
     * Extract module name from a requirement string.
     * Format: "module-name" or "module-name:^1.0"
     */
    private function extractModuleName(string $requirement): string
    {
        $parts = explode(':', $requirement);

        return $parts[0];
    }

    /**
     * Extract version constraint from a requirement string.
     * Returns null if no constraint specified.
     */
    private function extractVersionConstraint(string $requirement): ?string
    {
        $parts = explode(':', $requirement);

        return $parts[1] ?? null;
    }

    /**
     * Get the first missing dependency from the check result.
     */
    private function getFirstMissingDependency(DependencyCheckResultDTO $result): string
    {
        if ($result->missing !== []) {
            return $result->missing[0];
        }

        if ($result->versionMismatch !== []) {
            return array_key_first($result->versionMismatch);
        }

        return 'unknown';
    }

    /**
     * Where the module's config/settings.php is; a module found nowhere keeps its stored
     * path, whose missing file leaves only the values stored in the settings table.
     */
    private function settingsPath(Module $module): string
    {
        try {
            return $this->paths->resolve($module);
        } catch (ModuleNotFoundException) {
            return $module->path();
        }
    }
}
