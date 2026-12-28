<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Application\Modules\Services\ModuleChangeWindowInterface;
use App\Application\Modules\Services\ModuleInstallerInterface;
use App\Application\Modules\Services\ModuleRemovalWarningsInterface;
use App\Application\Modules\Services\ModuleSettingsConfigInterface;
use App\Application\Modules\Services\ModuleSettingsStoreInterface;
use App\Application\Modules\Services\UninstalledModulesInterface;
use App\Console\Commands\Module\ModuleDisableCommand;
use App\Console\Commands\Module\ModuleDiscoverCommand;
use App\Console\Commands\Module\ModuleEnableCommand;
use App\Console\Commands\Module\ModuleListCommand;
use App\Console\Commands\Module\ModuleMakeCommand;
use App\Console\Commands\Module\ModuleMakeControllerCommand;
use App\Console\Commands\Module\ModuleMakeDtoCommand;
use App\Console\Commands\Module\ModuleMakeEntityCommand;
use App\Console\Commands\Module\ModuleMakeFilamentResourceCommand;
use App\Console\Commands\Module\ModuleMakeMigrationCommand;
use App\Console\Commands\Module\ModuleMakeRequestCommand;
use App\Console\Commands\Module\ModuleMakeServiceCommand;
use App\Console\Commands\Module\ModuleMakeTestCommand;
use App\Console\Commands\Module\ModuleMakeVueComponentCommand;
use App\Console\Commands\Module\ModuleMakeVuePageCommand;
use App\Console\Commands\Module\ModuleMigrateCommand;
use App\Console\Commands\Module\ModulePublishAssetsCommand;
use App\Console\Commands\Module\ModuleSyncFromImageCommand;
use App\Console\Commands\Module\ModuleUninstallCommand;
use App\Filament\Support\ModuleSettingsPages;
use App\Infrastructure\Modules\Listeners\KeepQueueWorkersInStepWithModules;
use App\Infrastructure\Modules\Listeners\RefreshModuleSettingsForEachJob;
use App\Infrastructure\Modules\Services\CacheModuleChangeWindow;
use App\Infrastructure\Modules\Services\ModuleInstaller;
use App\Infrastructure\Modules\Services\ModuleRemovalWarnings;
use App\Infrastructure\Modules\Services\ModuleSettingsConfig;
use App\Infrastructure\Modules\Services\SettingsTableModuleSettingsStore;
use App\Infrastructure\Modules\Services\UninstalledModules;
use App\Modules\ModuleLoader;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

final class ModulesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__.'/../../config/modules.php',
            'modules'
        );

        $this->app->bind(ModuleInstallerInterface::class, ModuleInstaller::class);
        // Bound before any module provider registers: they read their settings through it
        $this->app->bind(ModuleSettingsStoreInterface::class, SettingsTableModuleSettingsStore::class);
        $this->app->bind(UninstalledModulesInterface::class, UninstalledModules::class);
        $this->app->bind(ModuleRemovalWarningsInterface::class, ModuleRemovalWarnings::class);
        // One per process: remembers the booted modules and the settings version they were read with (core#825)
        $this->app->singleton(ModuleSettingsConfigInterface::class, ModuleSettingsConfig::class);
        // Scoped: works out each module's settings page once per request, so a problem is logged once
        $this->app->scoped(ModuleSettingsPages::class);
        // One per process (never scoped: the queue worker forgets scoped instances between jobs), so
        // nested changes share their depth; the cache store is the one the queue restart signal uses
        $this->app->singleton(ModuleChangeWindowInterface::class, fn (Application $app): CacheModuleChangeWindow => new CacheModuleChangeWindow(
            $app->make('cache.store'),
            $app->make(EnabledModulesResolverInterface::class),
        ));
    }

    public function boot(): void
    {
        // Before each job a queue worker checks it still runs the modules the site has (core#624)
        Event::listen(Looping::class, KeepQueueWorkersInStepWithModules::class);
        // Before each job it reads the module settings saved since the worker booted (core#825)
        Event::listen(JobProcessing::class, RefreshModuleSettingsForEachJob::class);

        // Register console commands
        if ($this->app->runningInConsole()) {
            $this->commands([
                // Module management commands
                ModuleListCommand::class,
                ModuleDiscoverCommand::class,
                ModuleEnableCommand::class,
                ModuleDisableCommand::class,
                ModuleUninstallCommand::class,
                ModuleMigrateCommand::class,
                ModulePublishAssetsCommand::class,
                ModuleSyncFromImageCommand::class,
                // Module scaffolding commands
                ModuleMakeCommand::class,
                ModuleMakeEntityCommand::class,
                ModuleMakeControllerCommand::class,
                ModuleMakeRequestCommand::class,
                ModuleMakeServiceCommand::class,
                ModuleMakeDtoCommand::class,
                ModuleMakeMigrationCommand::class,
                ModuleMakeTestCommand::class,
                ModuleMakeFilamentResourceCommand::class,
                ModuleMakeVuePageCommand::class,
                ModuleMakeVueComponentCommand::class,
            ]);
        }

        // Always load module migrations from filesystem (needed for migrate:fresh)
        $this->loadAllModuleMigrations();

        // Boot enabled modules (only when database is available)
        $this->bootEnabledModules();
    }

    /**
     * Load migrations from every compatible module on disk, enabled or not, also when the modules
     * table does not exist yet (migrate:fresh). A migration may reference module classes, so an
     * incompatible module's migrations are never registered.
     */
    private function loadAllModuleMigrations(): void
    {
        try {
            $paths = $this->app->make(EnabledModulesResolverInterface::class)->migrationPaths();
        } catch (\Throwable $e) {
            logger()->error('[ModulesServiceProvider] Module migrations not loaded', ['error' => $e->getMessage()]);

            return;
        }

        foreach ($paths as $path) {
            $this->loadMigrationsFrom($path);
        }
    }

    private function bootEnabledModules(): void
    {
        try {
            // Skip module booting during migrations or when a database doesn't exist
            if (! $this->isDatabaseAvailable()) {
                return;
            }

            $this->app->make(ModuleLoader::class)->boot();
        } catch (\Throwable $e) {
            // Log the error for debugging (uncomment in development)
            logger()->error('[ModulesServiceProvider] Module boot failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    private function isDatabaseAvailable(): bool
    {
        try {
            DB::connection()->getPdo();

            // Also check if the modules table exists (needed for fresh installs)
            return Schema::hasTable('modules');
        } catch (\Throwable) {
            return false;
        }
    }
}
