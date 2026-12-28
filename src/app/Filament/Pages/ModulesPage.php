<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Application\Modules\DTOs\ModuleRemovalWarningsDTO;
use App\Application\Modules\Services\ModuleCompatibilityServiceInterface;
use App\Application\Modules\Services\ModuleInstallerInterface;
use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Application\Modules\Services\ModuleRemovalWarningsInterface;
use App\Application\Modules\Services\UninstalledModulesInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Enums\ModuleRemoval;
use App\Domain\Modules\Exceptions\InvalidModuleNameException;
use App\Domain\Modules\Exceptions\ModuleAlreadyDisabledException;
use App\Domain\Modules\Exceptions\ModuleAlreadyEnabledException;
use App\Domain\Modules\Exceptions\ModuleCannotUninstallException;
use App\Domain\Modules\Exceptions\ModuleDependencyException;
use App\Domain\Modules\Exceptions\ModuleIncompatibleException;
use App\Domain\Modules\Exceptions\ModuleInstallationException;
use App\Domain\Modules\Exceptions\ModuleNotFoundException;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Filament\Concerns\ChecksPermissions;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Filament\Impersonation\ReadsOnly;
use App\Filament\Support\ModuleSettingsPages;
use App\Filament\Support\PanelNavigationGroup;
use App\Modules\ModuleLoader;
use App\View\Modules\CompatibilityIssueFormatter;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * @property Schema $form
 */
final class ModulesPage extends Page implements HasForms
{
    use ChecksPermissions;
    use HasKnowledgeGuideAction;
    use InteractsWithForms;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-puzzle-piece';

    protected static ?int $navigationSort = 20;

    protected string $view = 'filament.pages.modules';

    public string $filter = 'all';

    public string $search = '';

    /**
     * @var array<int, TemporaryUploadedFile>|null
     */
    public ?array $zipFile = null;

    public ?string $confirmingUninstall = null;

    public bool $confirmDeleteData = false;

    /** What is lost was read and accepted, when the module warns of something and its data is deleted */
    public bool $acceptLoss = false;

    public ?string $confirmingDisable = null;

    /** @var array<string, ModuleRemovalWarningsDTO> what each module said in this request: asking takes time */
    private array $removalWarnings = [];

    protected TimezoneServiceInterface $timezone;

    /**
     * What a module leaves pending is asked in the request that opens the dialog, and its code may end it:
     * then only the page still open can say what to do (core#1391).
     */
    protected function setUpErrorNotifications(): void
    {
        foreach ([Response::HTTP_INTERNAL_SERVER_ERROR, Response::HTTP_GATEWAY_TIMEOUT] as $status) {
            $this->registerErrorNotification(
                title: __('modules.filament.request_failed.title'),
                body: __('modules.filament.request_failed.body'),
                statusCode: $status,
            );
        }
    }

    public static function getNavigationGroup(): string
    {
        return PanelNavigationGroup::System->getLabel();
    }

    /** Livewire injects the container dependencies of boot() on every request. */
    public function boot(TimezoneServiceInterface $timezone): void
    {
        $this->timezone = $timezone;
    }

    /** For the view: dates are always shown in the display zone. */
    protected function formatDate(DateTimeInterface|string $value, ?string $format = null): string
    {
        $date = $value instanceof DateTimeInterface ? $value : Carbon::parse($value);

        return $format === null ? $this->timezone->format($date) : $this->timezone->format($date, $format);
    }

    public function mount(): void
    {
        // Show notification from module enable/disable action
        $notification = session('module_action_notification');

        if ($notification !== null) {
            $builder = Notification::make()
                ->title($notification['title']);

            if (($notification['status'] ?? 'info') === 'success') {
                $builder->success();
            }

            $builder->send();
        }
    }

    public static function getNavigationLabel(): string
    {
        return __('modules.filament.page.navigation_label');
    }

    public function getTitle(): string
    {
        return __('modules.filament.page.title');
    }

    public function getDescription(): string
    {
        return __('modules.filament.page.description');
    }

    public static function canAccess(): bool
    {
        return self::userCan('modules.manage') || self::userCan('modules.configure');
    }

    /** Enabling, disabling, installing and uninstalling need `modules.manage`; `modules.configure` alone is read-only. */
    public function canManageModules(): bool
    {
        return self::userCan('modules.manage');
    }

    private function installRequiresMaintenanceMessage(): string
    {
        return __('modules.filament.install_form.maintenance_required');
    }

    /**
     * @return Collection<int, Module>
     */
    public function getModules(ModuleManagerServiceInterface $moduleManager): Collection
    {
        $modules = match ($this->filter) {
            'enabled' => $moduleManager->enabled()->all(),
            'disabled' => collect($moduleManager->all()->all())->filter(fn (Module $m) => $m->isDisabled())->values()->all(),
            default => $moduleManager->all()->all(),
        };

        $collection = collect($modules);

        if ($this->search !== '') {
            $search = strtolower($this->search);
            $collection = $collection->filter(fn (Module $module): bool => str_contains(strtolower($module->name()->value), $search)
                || str_contains(strtolower($module->displayName()), $search)
                || str_contains(strtolower($module->description()), $search));
        }

        return $collection->sortBy(fn (Module $m) => $m->name()->value);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('discover')
                ->visible(fn (): bool => $this->canManageModules())
                ->label(__('modules.filament.actions.discover'))
                ->icon('heroicon-o-magnifying-glass')
                ->color('gray')
                ->action(function (ModuleManagerServiceInterface $moduleManager): void {
                    abort_unless($this->canManageModules(), 403);

                    $discovered = $moduleManager->discover();
                    $count = $discovered->count();

                    if ($count > 0) {
                        Notification::make()
                            ->title(__('modules.filament.notifications.discovered', ['count' => $count]))
                            ->success()
                            ->send();
                    } else {
                        Notification::make()
                            ->title(__('modules.filament.notifications.no_new_modules'))
                            ->info()
                            ->send();
                    }
                }),

            Action::make('install')
                ->visible(fn (): bool => $this->canManageModules())
                ->label(__('modules.filament.install_form.submit'))
                ->icon('heroicon-o-arrow-up-tray')
                ->color('primary')
                ->schema([
                    FileUpload::make('zipFile')
                        ->label(__('modules.filament.install_form.file_label'))
                        ->helperText(__('modules.filament.install_form.file_help', ['size' => 50]))
                        ->acceptedFileTypes(['application/zip', 'application/x-zip-compressed'])
                        ->maxSize(50 * 1024) // 50MB in KB
                        ->required()
                        ->storeFiles(false), // Don't store, get the TemporaryUploadedFile directly
                ])
                ->modalHeading(__('modules.filament.install_form.title'))
                ->modalDescription(__('modules.filament.install_form.description'))
                ->modalSubmitActionLabel(__('modules.filament.install_form.submit'))
                // Installing (or updating from a ZIP) replaces code and runs migrations
                ->disabled(fn (SettingsServiceInterface $settings): bool => ! $settings->isMaintenanceModeEnabled())
                ->tooltip(fn (SettingsServiceInterface $settings): ?string => $settings->isMaintenanceModeEnabled()
                    ? null
                    : $this->installRequiresMaintenanceMessage())
                ->action(function (array $data, ModuleInstallerInterface $installer, ModuleManagerServiceInterface $moduleManager): void {
                    abort_unless($this->canManageModules(), 403);

                    try {
                        $uploadedFile = $this->resolveUploadedFile($data['zipFile']);
                    } catch (ModuleInstallationException $e) {
                        $this->notifyCannotInstall($e->getMessage());

                        return;
                    }

                    $this->installPackage($uploadedFile, $installer, $moduleManager);
                }),
            ...array_filter([$this->knowledgeGuideAction('core.panel.modules')]),
        ];
    }

    private function installPackage(UploadedFile $uploadedFile, ModuleInstallerInterface $installer, ModuleManagerServiceInterface $moduleManager): void
    {
        abort_unless($this->canManageModules(), 403);

        try {
            // Peek at the manifest to determine if this is an install or update
            $manifest = $installer->peekManifest($uploadedFile);
            $isUpdate = $installer->moduleExists($manifest->name);

            if ($isUpdate) {
                $manifest = $installer->updateFromZip($uploadedFile);

                session()->flash('module_action_notification', [
                    'title' => __('modules.filament.notifications.updated', [
                        'name' => $manifest->name,
                        'version' => $manifest->version,
                    ]),
                    'status' => 'success',
                ]);
            } else {
                $manifest = $installer->installFromZip($uploadedFile);

                // Discover to register in DB
                $moduleManager->discover();

                session()->flash('module_action_notification', [
                    'title' => __('modules.filament.notifications.installed', ['name' => $manifest->name]),
                    'status' => 'success',
                ]);
            }

            $this->js('window.location.href = '.json_encode(self::getUrl()));
        } catch (ModuleIncompatibleException $e) {
            Notification::make()
                ->title(app(CompatibilityIssueFormatter::class)->incompatiblePackage($e->moduleName, $e->version, $e->issues))
                ->danger()
                ->send();
        } catch (ModuleInstallationException $e) {
            $this->notifyCannotInstall($e->getMessage());
        }
    }

    private function notifyCannotInstall(string $error): void
    {
        Notification::make()
            ->title(__('modules.filament.notifications.cannot_install', ['error' => $error]))
            ->danger()
            ->send();
    }

    public function enableModule(string $name, ModuleManagerServiceInterface $moduleManager): void
    {
        abort_unless($this->canManageModules(), 403);

        $displayName = $name;

        try {
            // Get display name and installation status before enabling
            $moduleName = new ModuleName($name);
            $module = $moduleManager->find($moduleName);
            $displayName = $module?->displayName() ?? $name;
            $wasInstalled = $module?->isInstalled() ?? false;

            // Enable will run migrations only if not already installed
            $moduleManager->enable($moduleName);

            // Build notification message
            $message = __('modules.filament.notifications.enabled', ['name' => $displayName]);

            // Only mention migrations if this was a fresh install
            if (! $wasInstalled) {
                $message .= ' '.__('modules.filament.notifications.migrations_run_first_install');
            }

            Notification::make()
                ->title($message)
                ->success()
                ->send();
        } catch (ModuleIncompatibleException $e) {
            Notification::make()
                ->title(app(CompatibilityIssueFormatter::class)->cannotEnable($displayName, $e->issues))
                ->danger()
                ->send();
        } catch (ModuleNotFoundException|ModuleAlreadyEnabledException|ModuleDependencyException $e) {
            Notification::make()
                ->title(__('modules.filament.notifications.cannot_enable', ['error' => $e->getMessage()]))
                ->danger()
                ->send();
        }
    }

    /**
     * Asks first only when there is something to tell (core#1379): what the module leaves pending, or that
     * it could not be checked. Any other module is turned off at once, and one others need says so at once.
     */
    public function confirmDisable(string $name, ModuleManagerServiceInterface $moduleManager): void
    {
        abort_unless($this->canManageModules(), 403);

        $needed = collect($this->getDependents($name, $moduleManager))->contains(static fn (Module $module): bool => $module->isEnabled());

        if ($needed || $this->removalWarnings($name, ModuleRemoval::Disable)->isEmpty()) {
            $this->disableModule($name, $moduleManager);

            return;
        }

        $this->confirmingDisable = $name;
        $this->dispatch('open-modal', id: 'confirm-disable');
    }

    #[ReadsOnly]
    public function cancelDisable(): void
    {
        $this->confirmingDisable = null;
        $this->dispatch('close-modal', id: 'confirm-disable');
    }

    /**
     * For the dialogs: what the module leaves pending or takes with it, in its own words. A module that is
     * not there has nothing to say: turning it off or uninstalling it says so.
     */
    public function removalWarnings(string $name, ModuleRemoval $removal): ModuleRemovalWarningsDTO
    {
        abort_unless($this->canManageModules(), 403);

        $module = $this->moduleNamed($name);

        return $this->removalWarnings[$name.':'.$removal->value] ??= $module instanceof Module
            ? app(ModuleRemovalWarningsInterface::class)->of($module, $removal)
            : ModuleRemovalWarningsDTO::of([]);
    }

    /** The module the dialog to turn one off is about */
    public function moduleToDisable(): ?Module
    {
        abort_unless($this->canManageModules(), 403);

        return $this->confirmingDisable === null ? null : $this->moduleNamed($this->confirmingDisable);
    }

    private function moduleNamed(string $name): ?Module
    {
        try {
            return app(ModuleManagerServiceInterface::class)->find(new ModuleName($name));
        } catch (InvalidModuleNameException) {
            return null;
        }
    }

    /** What the uninstall dialog says now, by whether the data goes too */
    public function uninstallWarnings(): ModuleRemovalWarningsDTO
    {
        abort_unless($this->canManageModules(), 403);

        return $this->removalWarnings(
            (string) $this->confirmingUninstall,
            $this->confirmDeleteData ? ModuleRemoval::UninstallDeletingData : ModuleRemoval::UninstallKeepingData,
        );
    }

    /** The box is for what was read: another choice has another text */
    public function updatedConfirmDeleteData(): void
    {
        $this->acceptLoss = false;
        $this->resetErrorBag('acceptLoss');
    }

    public function disableModule(string $name, ModuleManagerServiceInterface $moduleManager): void
    {
        abort_unless($this->canManageModules(), 403);

        if ($this->confirmingDisable !== null) {
            $this->cancelDisable();
        }

        try {
            // Get display name before disabling
            $module = $moduleManager->find(new ModuleName($name));
            $displayName = $module?->displayName() ?? $name;

            $moduleManager->disable(new ModuleName($name));

            Notification::make()
                ->title(__('modules.filament.notifications.disabled', ['name' => $displayName]))
                ->success()
                ->send();
        } catch (ModuleNotFoundException|ModuleAlreadyDisabledException|ModuleDependencyException $e) {
            Notification::make()
                ->title(__('modules.filament.notifications.cannot_disable', ['error' => $e->getMessage()]))
                ->danger()
                ->send();
        }
    }

    #[ReadsOnly]
    public function confirmUninstall(string $name): void
    {
        abort_unless($this->canManageModules(), 403);

        $this->confirmingUninstall = $name;
        $this->confirmDeleteData = false;
        $this->updatedConfirmDeleteData();
        $this->dispatch('open-modal', id: 'confirm-uninstall');
    }

    #[ReadsOnly]
    public function cancelUninstall(): void
    {
        $this->confirmingUninstall = null;
        $this->confirmDeleteData = false;
        $this->updatedConfirmDeleteData();
        $this->dispatch('close-modal', id: 'confirm-uninstall');
    }

    /**
     * For the uninstall dialog: whether keeping the data may keep something about people, out of reach
     * of exports and erasures from then on (core#1070). Said too when it cannot be told.
     */
    public function mayLeavePersonalData(?Module $module): bool
    {
        try {
            return $module instanceof Module && app(UninstalledModulesInterface::class)->mayLeavePersonalData($module);
        } catch (Throwable $exception) {
            report($exception);

            return true;
        }
    }

    public function uninstallModule(ModuleManagerServiceInterface $moduleManager): void
    {
        abort_unless($this->canManageModules(), 403);

        $name = $this->confirmingUninstall;

        if ($name === null) {
            return;
        }

        $this->resetErrorBag('acceptLoss');

        // Deleting the data cannot be undone: what the module says is lost has to be accepted (core#1379)
        if ($this->confirmDeleteData && ! $this->acceptLoss && $this->uninstallWarnings()->texts !== []) {
            $this->addError('acceptLoss', __('modules.filament.confirm.accept_loss_required'));

            return;
        }

        try {
            // Get display name before uninstalling
            $module = $moduleManager->find(new ModuleName($name));
            $displayName = $module?->displayName() ?? $name;

            $moduleManager->uninstall(new ModuleName($name), $this->confirmDeleteData);

            // Build notification message
            $message = __('modules.filament.notifications.uninstalled', ['name' => $displayName]);
            $notification = Notification::make()->title($message)->success();

            if ($this->confirmDeleteData && $this->isStillNoted($name)) {
                $notification->body(__('modules.filament.notifications.data_may_remain'))->warning()->persistent();
            } elseif ($this->confirmDeleteData) {
                $notification->title($message.' '.__('modules.filament.notifications.data_deleted'));
            }

            $this->confirmingUninstall = null;
            $this->confirmDeleteData = false;
            $this->acceptLoss = false;

            $notification->send();

            $this->dispatch('close-modal', id: 'confirm-uninstall');
        } catch (ModuleNotFoundException|ModuleCannotUninstallException $e) {
            Notification::make()
                ->title(__('modules.filament.notifications.cannot_uninstall', ['error' => $e->getMessage()]))
                ->danger()
                ->send();
        }
    }

    /**
     * Whether a module uninstalled deleting its data is still named to exports and erasures: no table
     * was deleted, so an earlier version's may still be there (core#1070). Said too when it cannot be
     * read, never that the data is gone.
     */
    private function isStillNoted(string $name): bool
    {
        try {
            return array_key_exists($name, app(UninstalledModulesInterface::class)->labels());
        } catch (Throwable $exception) {
            report($exception);

            return true;
        }
    }

    #[ReadsOnly]
    public function setFilter(string $filter): void
    {
        $this->filter = $filter;
    }

    public function updatedSearch(): void
    {
        // Livewire will re-render automatically
    }

    /**
     * @return array<string, Module>
     */
    public function getDependents(string $name, ModuleManagerServiceInterface $moduleManager): array
    {
        try {
            $dependents = $moduleManager->getDependents(new ModuleName($name));

            return collect($dependents->all())
                ->mapWithKeys(fn (Module $m) => [$m->name()->value => $m])
                ->all();
        } catch (ModuleNotFoundException) {
            return [];
        }
    }

    /**
     * Read from module.json on disk; the result is memoized by the compatibility service.
     *
     * @return array{compatible: bool, reasons: list<string>}
     */
    public function getCompatibility(string $name): array
    {
        try {
            $result = app(ModuleCompatibilityServiceInterface::class)->checkInstalled(new ModuleName($name));
        } catch (InvalidModuleNameException) {
            return ['compatible' => false, 'reasons' => []];
        }

        $formatter = app(CompatibilityIssueFormatter::class);

        return [
            'compatible' => $result->isCompatible(),
            'reasons' => array_map($formatter->format(...), $result->issues),
        ];
    }

    /**
     * Where the «Configuración» button of a module leads, or null for no button. A module that
     * declares its own settings page gets that page, only for users who may open it (never a link
     * that ends in a 403) and never the generic page instead. Any other module gets the generic
     * page when it has a settings schema, since without one that page has nothing to show.
     */
    public function settingsUrl(string $name): ?string
    {
        $pages = app(ModuleSettingsPages::class);

        if ($pages->declaresPage($name)) {
            return $pages->accessibleUrl($name);
        }

        $provider = app(ModuleLoader::class)->getProvider($name);

        if ($provider === null || $provider->getSettingsSchema() === [] || ! ModuleSettingsPage::canAccess()) {
            return null;
        }

        return ModuleSettingsPage::getUrl(['module' => $name]);
    }

    private function resolveUploadedFile(mixed $tempFile): UploadedFile
    {
        if ($tempFile instanceof TemporaryUploadedFile) {
            return new UploadedFile(
                $tempFile->getRealPath(),
                $tempFile->getClientOriginalName(),
                $tempFile->getMimeType(),
                null,
                true
            );
        }

        if (is_string($tempFile)) {
            $filePath = storage_path('app/'.$tempFile);

            if (! file_exists($filePath)) {
                throw ModuleInstallationException::invalidZip();
            }

            return new UploadedFile(
                $filePath,
                basename($filePath),
                'application/zip',
                null,
                true
            );
        }

        throw ModuleInstallationException::invalidZip();
    }
}
