<?php

declare(strict_types=1);

namespace App\Console\Commands\Module;

use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Application\Modules\Services\ModuleRemovalWarningsInterface;
use App\Application\Modules\Services\UninstalledModulesInterface;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Enums\ModuleRemoval;
use App\Domain\Modules\Exceptions\InvalidModuleNameException;
use App\Domain\Modules\Exceptions\ModuleCannotUninstallException;
use App\Domain\Modules\Exceptions\ModuleNotFoundException;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Infrastructure\Modules\Services\ModulePathResolver;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Uninstalls a disabled module, as the panel does. Without asking it, it is the way out for one whose
 * code ends the process of whoever asks what it leaves pending (core#1391).
 */
final class ModuleUninstallCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'module:uninstall
        {module : The name of the module to uninstall, which has to be disabled}
        {--without-asking : Run none of its code but the migrations that delete its data, for a module that breaks or hangs when asked}
        {--delete-data : Delete its tables and settings too, which cannot be undone}
        {--force : Do not ask for confirmation}';

    /**
     * @var string
     */
    protected $description = 'Uninstall a disabled module, keeping its data unless told otherwise';

    public function __construct(
        private readonly ModuleManagerServiceInterface $moduleManager,
        private readonly ModuleRemovalWarningsInterface $removalWarnings,
        private readonly UninstalledModulesInterface $uninstalled,
        private readonly ModulePathResolver $paths,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        /** @var string $moduleName */
        $moduleName = $this->argument('module');
        $deleteData = (bool) $this->option('delete-data');
        $withoutAsking = (bool) $this->option('without-asking');

        try {
            $name = new ModuleName($moduleName);
            $module = $this->moduleManager->find($name) ?? throw ModuleNotFoundException::withName($moduleName);

            if ($module->isEnabled()) {
                return $this->refuse($this->disableItFirst($name, $withoutAsking));
            }

            $this->refuseIfNeeded($name);

            if ($deleteData && ! $this->hasFiles($module)) {
                return $this->refuse($this->text('files_gone', $name));
            }

            $this->sayWhatIsLost($module, $deleteData, $withoutAsking);

            $refusal = $this->refusalToGoOn($name, $deleteData);

            if ($refusal !== null) {
                return $this->refuse($refusal);
            }

            // Somebody may have turned it on while the question waited
            if ($this->moduleManager->find($name)?->isEnabled()) {
                return $this->refuse($this->disableItFirst($name, $withoutAsking));
            }

            $this->moduleManager->uninstall($name, $deleteData, $withoutAsking);
        } catch (InvalidModuleNameException|ModuleNotFoundException) {
            return $this->refuse((string) __('modules.errors.not_found', ['name' => $moduleName]));
        } catch (ModuleCannotUninstallException $e) {
            return $this->refuse((string) __('modules.filament.notifications.cannot_uninstall', ['error' => $e->getMessage()]));
        }

        $this->info((string) __('modules.filament.notifications.uninstalled', ['name' => $name->value]));
        $this->sayWhatStays($name, $deleteData);

        return self::SUCCESS;
    }

    /** One that dies when asked would die when it is disabled too */
    private function disableItFirst(ModuleName $name, bool $withoutAsking): string
    {
        return (string) __('modules.commands.uninstall.enabled', [
            'name' => $name->value,
            'command' => "php artisan module:disable {$name->value}".($withoutAsking ? ' --without-asking' : ''),
        ]);
    }

    /**
     * Before anything is asked: a module others need will not be uninstalled.
     */
    private function refuseIfNeeded(ModuleName $name): void
    {
        $needing = array_map(
            static fn (Module $module): string => $module->name()->value,
            array_values($this->moduleManager->getDependents($name)->enabled()->all()),
        );

        if ($needing !== []) {
            throw ModuleCannotUninstallException::hasDependents($name->value, $needing);
        }
    }

    /** Its migrations are among them, and nothing else can delete its tables */
    private function hasFiles(Module $module): bool
    {
        try {
            $this->paths->resolve($module);

            return true;
        } catch (ModuleNotFoundException) {
            return false;
        }
    }

    private function sayWhatIsLost(Module $module, bool $deleteData, bool $withoutAsking): void
    {
        $mayLeavePersonalData = ! $deleteData && $this->mayLeavePersonalData($module, $withoutAsking);

        if ($withoutAsking) {
            $this->warn($this->text('not_asked', $module->name()));

            if ($mayLeavePersonalData) {
                $this->warn($this->text('policy_copy', $module->name()));
            }
        } else {
            $this->sayWhatItLeavesPending($module, $deleteData ? ModuleRemoval::UninstallDeletingData : ModuleRemoval::UninstallKeepingData);
        }

        if ($mayLeavePersonalData) {
            $this->warn((string) __('modules.filament.confirm.personal_data_warning'));
        }

        if ($deleteData) {
            $this->warn($this->text('delete_warning', $module->name()));
            $this->warn($this->text('delete_may_stop', $module->name()));
        }
    }

    private function sayWhatItLeavesPending(Module $module, ModuleRemoval $removal): void
    {
        $warnings = $this->removalWarnings->of($module, $removal);

        foreach ($warnings->texts as $text) {
            $this->warn(OutputFormatter::escape($text));
        }

        if (! $warnings->checked) {
            $this->warn((string) __('modules.filament.confirm.unchecked_uninstall'));
        }
    }

    /**
     * Deleting the data cannot be undone, so it takes two answers. Without anybody to give them, nothing is
     * done unless it was said beforehand.
     *
     * @return string|null why nothing is uninstalled, or null to go on
     */
    private function refusalToGoOn(ModuleName $name, bool $deleteData): ?string
    {
        if ($this->option('force')) {
            return null;
        }

        if (! $this->input->isInteractive()) {
            return $this->text('needs_force', $name);
        }

        if (! $this->confirm($this->text($deleteData ? 'confirm_delete' : 'confirm_keep', $name))) {
            return $this->text('cancelled', $name);
        }

        return $deleteData && $this->ask($this->text('type_name', $name)) !== $name->value
            ? $this->text('name_mismatch', $name)
            : null;
    }

    private function sayWhatStays(ModuleName $name, bool $deleteData): void
    {
        $noted = $this->isNoted($name);

        if ($deleteData) {
            $noted
                ? $this->warn($this->text('tables_left', $name))
                : $this->info((string) __('modules.filament.notifications.data_deleted'));
        } elseif ($noted) {
            $this->warn($this->text('noted', $name));
        }
    }

    /** Said too when it cannot be told: uninstalling it refuses then, touching nothing */
    private function mayLeavePersonalData(Module $module, bool $withoutAsking): bool
    {
        try {
            return $this->uninstalled->mayLeavePersonalData($module, $withoutAsking);
        } catch (Throwable $exception) {
            report($exception);

            return true;
        }
    }

    /** Never that the data is gone when it cannot be read */
    private function isNoted(ModuleName $name): bool
    {
        try {
            return array_key_exists($name->value, $this->uninstalled->labels());
        } catch (Throwable $exception) {
            report($exception);

            return true;
        }
    }

    private function text(string $key, ModuleName $name): string
    {
        return (string) __('modules.commands.uninstall.'.$key, ['name' => $name->value]);
    }

    private function refuse(string $why): int
    {
        $this->error(OutputFormatter::escape($why));

        return self::FAILURE;
    }
}
