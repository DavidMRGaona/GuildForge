<?php

declare(strict_types=1);

namespace App\Infrastructure\Modules\Listeners;

use App\Application\Legal\Services\SharedPolicyAssemblyInterface;
use App\Infrastructure\Modules\Services\SettingsTableModuleSettingsStore;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;

/**
 * The privacy policy put together a moment ago is no longer what would come out once a module is turned on or off,
 * updated, uninstalled or has other settings (core#1286): the next person to ask gets a new one.
 */
final readonly class ForgetAssembledPolicyOnModuleChange
{
    public function __construct(private SharedPolicyAssemblyInterface $assemblies) {}

    public function handle(object $event): void
    {
        $this->assemblies->forget();
    }

    /**
     * Whoever writes them: the panel's generic page, a page of the module or a command.
     */
    public function settingChanged(SettingModel $setting): void
    {
        if (str_starts_with((string) $setting->key, SettingsTableModuleSettingsStore::KEY_PREFIX)) {
            $this->assemblies->forget();
        }
    }
}
