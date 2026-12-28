<?php

declare(strict_types=1);

namespace App\Infrastructure\Modules\Services;

use App\Application\Modules\Services\UninstalledModulesInterface;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Infrastructure\Persistence\Eloquent\Models\UninstalledModuleModel;
use App\Modules\ModuleLoader;
use App\Modules\ModuleServiceProvider;
use Throwable;

/**
 * Keeps them in `uninstalled_modules` (core#1070). A module says what it keeps in its provider, which
 * a disabled one does not have loaded: the loader builds it without registering it.
 */
final readonly class UninstalledModules implements UninstalledModulesInterface
{
    public function __construct(
        private ModuleLoader $loader,
    ) {}

    public function labels(): array
    {
        $labels = [];

        foreach (UninstalledModuleModel::query()->orderBy('name')->get() as $module) {
            $labels[$module->name] = $module->display_name;
        }

        return $labels;
    }

    public function versions(): array
    {
        $versions = [];

        foreach (UninstalledModuleModel::query()->whereNotNull('version')->orderBy('name')->get() as $module) {
            $versions[$module->name] = (string) $module->version;
        }

        return $versions;
    }

    public function mayLeavePersonalData(Module $module, bool $withoutAsking = false): bool
    {
        // Discovered, never turned on: only what an earlier installation left behind
        if (! $module->isInstalled()) {
            return UninstalledModuleModel::query()->whereKey($module->name()->value)->exists();
        }

        if ($withoutAsking) {
            return true;
        }

        try {
            $provider = $this->loader->providerOf($module);

            // Its silence is never taken for nothing, not even without tables: it may send data elsewhere
            return ! $provider instanceof ModuleServiceProvider
                || $provider->registerPersonalDataSources() !== []
                || ! $provider->keepsNoPersonalData();
        } catch (Throwable) {
            // It cannot say: never taken for nothing
            return true;
        }
    }

    public function remember(Module $module, ?string $version): void
    {
        $label = trim($module->displayName());

        UninstalledModuleModel::query()->updateOrCreate(
            ['name' => $module->name()->value],
            ['display_name' => $label !== '' ? $label : $module->name()->value, 'version' => $version, 'uninstalled_at' => now()],
        );
    }

    public function forget(ModuleName $name): void
    {
        UninstalledModuleModel::query()->whereKey($name->value)->delete();
    }
}
