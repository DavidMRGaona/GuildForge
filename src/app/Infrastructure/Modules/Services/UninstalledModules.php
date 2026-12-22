<?php

declare(strict_types=1);

namespace App\Infrastructure\Modules\Services;

use App\Application\Modules\Services\UninstalledModulesInterface;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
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
        private ModulePathResolver $paths = new ModulePathResolver,
    ) {}

    public function labels(): array
    {
        $labels = [];

        foreach (UninstalledModuleModel::query()->orderBy('name')->get() as $module) {
            $labels[$module->name] = $module->display_name;
        }

        return $labels;
    }

    public function mayLeavePersonalData(Module $module): bool
    {
        // Discovered, never turned on: only what an earlier installation left behind
        if (! $module->isInstalled()) {
            return UninstalledModuleModel::query()->whereKey($module->name()->value)->exists();
        }

        try {
            $provider = $this->loader->providerOf($module);

            return ! $provider instanceof ModuleServiceProvider
                || $provider->registerPersonalDataSources() !== []
                || (! $provider->keepsNoPersonalData() && $this->keepsSomething($module));
        } catch (Throwable) {
            // It cannot say: never taken for nothing
            return true;
        }
    }

    public function remember(Module $module): void
    {
        $label = trim($module->displayName());

        UninstalledModuleModel::query()->updateOrCreate(
            ['name' => $module->name()->value],
            ['display_name' => $label !== '' ? $label : $module->name()->value, 'uninstalled_at' => now()],
        );
    }

    public function forget(ModuleName $name): void
    {
        UninstalledModuleModel::query()->whereKey($name->value)->delete();
    }

    /** Tables of its own, or settings saved in the panel */
    private function keepsSomething(Module $module): bool
    {
        return glob($this->paths->resolve($module).'/database/migrations/*.php') !== []
            || SettingModel::query()->where('key', SettingsTableModuleSettingsStore::KEY_PREFIX.$module->name()->value)->exists();
    }
}
