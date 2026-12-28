<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Pages;

use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Application\Modules\Services\UninstalledModulesInterface;
use App\Domain\Modules\Events\ModuleUninstalled;
use App\Filament\Pages\ModulesPage;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UninstalledModuleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Notifications\Notification;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Tests\TestCase;

final class ModuleUninstallTest extends TestCase
{
    use LazilyRefreshDatabase;

    private string $modulesPath;

    private string $testId;

    protected function setUp(): void
    {
        parent::setUp();

        // Use unique ID for parallel test isolation
        $this->testId = 'uninstall_'.bin2hex(random_bytes(8));
        $this->modulesPath = storage_path("app/test-modules-uninstall-{$this->testId}");
        File::ensureDirectoryExists($this->modulesPath);
        config(['modules.path' => $this->modulesPath]);
    }

    protected function tearDown(): void
    {
        // Clean up unique directory for this test
        if (File::isDirectory($this->modulesPath)) {
            File::deleteDirectory($this->modulesPath);
        }

        parent::tearDown();
    }

    public function test_can_uninstall_disabled_module(): void
    {
        $user = UserModel::factory()->admin()->create();

        // Create module directory
        $modulePath = $this->modulesPath.'/test-module';
        File::ensureDirectoryExists($modulePath);
        File::put($modulePath.'/module.json', json_encode(['name' => 'test-module'], JSON_THROW_ON_ERROR));

        $module = ModuleModel::factory()->disabled()->create([
            'name' => 'test-module',
            'path' => $modulePath,
        ]);

        $this->actingAs($user);

        // Fake events and reset the singleton to pick up the fake dispatcher
        Event::fake([ModuleUninstalled::class]);

        // Force re-resolution of the service so it picks up the faked EventDispatcher
        $this->app->forgetInstance(ModuleManagerServiceInterface::class);

        Livewire::test(ModulesPage::class)
            ->set('confirmingUninstall', 'test-module')
            ->call('uninstallModule')
            ->assertNotified();

        $this->assertDatabaseMissing('modules', [
            'id' => $module->id,
        ]);

        $this->assertFalse(File::isDirectory($modulePath));

        Event::assertDispatched(ModuleUninstalled::class, fn ($event) => $event->moduleName === 'test-module');
    }

    public function test_cannot_uninstall_module_with_enabled_dependents(): void
    {
        $user = UserModel::factory()->admin()->create();

        // Create base module directory
        $baseModulePath = $this->modulesPath.'/base-module';
        File::makeDirectory($baseModulePath, 0755, true);
        File::put($baseModulePath.'/module.json', json_encode(['name' => 'base-module'], JSON_THROW_ON_ERROR));

        ModuleModel::factory()->disabled()->create([
            'name' => 'base-module',
            'path' => $baseModulePath,
        ]);

        ModuleModel::factory()->enabled()->create([
            'name' => 'dependent-module',
            'dependencies' => ['base-module'],
        ]);

        $this->actingAs($user);

        Livewire::test(ModulesPage::class)
            ->set('confirmingUninstall', 'base-module')
            ->call('uninstallModule')
            ->assertNotified();

        // Module should still exist
        $this->assertDatabaseHas('modules', [
            'name' => 'base-module',
        ]);

        // Module directory should still exist
        $this->assertTrue(File::isDirectory($baseModulePath));
    }

    public function test_uninstall_removes_database_record(): void
    {
        $user = UserModel::factory()->admin()->create();

        $modulePath = $this->modulesPath.'/removable-module';
        File::makeDirectory($modulePath, 0755, true);
        File::put($modulePath.'/module.json', json_encode(['name' => 'removable-module'], JSON_THROW_ON_ERROR));

        $module = ModuleModel::factory()->disabled()->create([
            'name' => 'removable-module',
            'path' => $modulePath,
        ]);

        $this->actingAs($user);

        $this->assertDatabaseHas('modules', ['id' => $module->id]);

        Livewire::test(ModulesPage::class)
            ->set('confirmingUninstall', 'removable-module')
            ->call('uninstallModule');

        $this->assertDatabaseMissing('modules', ['id' => $module->id]);
    }

    public function test_uninstall_removes_files(): void
    {
        $user = UserModel::factory()->admin()->create();

        $modulePath = $this->modulesPath.'/file-module';
        File::makeDirectory($modulePath.'/src', 0755, true);
        File::put($modulePath.'/module.json', json_encode(['name' => 'file-module'], JSON_THROW_ON_ERROR));
        File::put($modulePath.'/src/ServiceProvider.php', '<?php');

        ModuleModel::factory()->disabled()->create([
            'name' => 'file-module',
            'path' => $modulePath,
        ]);

        $this->assertTrue(File::isDirectory($modulePath));
        $this->assertTrue(File::exists($modulePath.'/module.json'));
        $this->assertTrue(File::exists($modulePath.'/src/ServiceProvider.php'));

        $this->actingAs($user);

        Livewire::test(ModulesPage::class)
            ->set('confirmingUninstall', 'file-module')
            ->call('uninstallModule');

        $this->assertFalse(File::isDirectory($modulePath));
        $this->assertFalse(File::exists($modulePath.'/module.json'));
    }

    public function test_uninstall_falls_back_to_config_path_when_stored_path_is_stale(): void
    {
        $user = UserModel::factory()->admin()->create();

        // Create module directory at the config-based path
        $configPath = $this->modulesPath.'/stale-path-module';
        File::ensureDirectoryExists($configPath);
        File::put($configPath.'/module.json', json_encode(['name' => 'stale-path-module'], JSON_THROW_ON_ERROR));

        // Store a stale/wrong path in the DB record
        $module = ModuleModel::factory()->disabled()->create([
            'name' => 'stale-path-module',
            'path' => '/nonexistent/old/path/stale-path-module',
        ]);

        $this->actingAs($user);

        Livewire::test(ModulesPage::class)
            ->set('confirmingUninstall', 'stale-path-module')
            ->call('uninstallModule');

        $this->assertDatabaseMissing('modules', ['id' => $module->id]);
        $this->assertFalse(File::isDirectory($configPath));
    }

    public function test_uninstall_dispatches_event(): void
    {
        $user = UserModel::factory()->admin()->create();

        $modulePath = $this->modulesPath.'/event-module';
        File::makeDirectory($modulePath, 0755, true);
        File::put($modulePath.'/module.json', json_encode(['name' => 'event-module'], JSON_THROW_ON_ERROR));

        ModuleModel::factory()->disabled()->create([
            'name' => 'event-module',
            'version' => '2.0.0',
            'path' => $modulePath,
        ]);

        $this->actingAs($user);

        // Fake events and reset the singleton to pick up the fake dispatcher
        Event::fake([ModuleUninstalled::class]);
        $this->app->forgetInstance(ModuleManagerServiceInterface::class);

        Livewire::test(ModulesPage::class)
            ->set('confirmingUninstall', 'event-module')
            ->call('uninstallModule');

        Event::assertDispatched(ModuleUninstalled::class, fn ($event) => $event->moduleName === 'event-module'
            && $event->moduleVersion === '2.0.0');
    }

    public function test_the_dialog_says_what_keeping_the_data_means_for_personal_data(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        ModuleModel::factory()->disabled()->create(['name' => 'game-tables', 'installed_at' => now()]);
        // Discovered, never turned on: it has nothing to leave behind
        ModuleModel::factory()->disabled()->create(['name' => 'link-page', 'installed_at' => null]);
        $warning = __('modules.filament.confirm.personal_data_warning');

        Livewire::test(ModulesPage::class)
            ->assertDontSee($warning)
            ->call('confirmUninstall', 'game-tables')
            ->assertSee($warning)
            ->call('confirmUninstall', 'link-page')
            ->assertDontSee($warning);
    }

    public function test_the_dialog_warns_when_it_cannot_tell(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        ModuleModel::factory()->disabled()->create(['name' => 'link-page', 'installed_at' => null]);
        $unreadable = Mockery::mock(UninstalledModulesInterface::class);
        $unreadable->shouldReceive('mayLeavePersonalData')->andThrow(new RuntimeException('unreadable'));
        $this->app->instance(UninstalledModulesInterface::class, $unreadable);

        Livewire::test(ModulesPage::class)
            ->call('confirmUninstall', 'link-page')
            ->assertSee(__('modules.filament.confirm.personal_data_warning'));
    }

    public function test_it_says_the_data_is_deleted_only_when_nothing_is_left_to_name(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $uninstalled = static fn (string $name): string => __('modules.filament.notifications.uninstalled', ['name' => $name]);

        ModuleModel::factory()->disabled()->create(['name' => 'surveys', 'display_name' => 'Encuestas', 'installed_at' => now(), 'path' => $this->emptyModule('surveys')]);
        Livewire::test(ModulesPage::class)
            ->set('confirmingUninstall', 'surveys')
            ->set('confirmDeleteData', true)
            ->call('uninstallModule')
            ->assertNotified($uninstalled('Encuestas').' '.__('modules.filament.notifications.data_deleted'));

        // Put back in a version without the old migrations: the table of the one before stays
        Schema::create('gametables_guests', static fn (Blueprint $table) => $table->id());
        ModuleModel::factory()->disabled()->create(['name' => 'game-tables', 'display_name' => 'Mesas de juego', 'installed_at' => null, 'path' => $this->emptyModule('game-tables')]);
        UninstalledModuleModel::query()->create(['name' => 'game-tables', 'display_name' => 'Mesas de juego', 'uninstalled_at' => now()]);
        Livewire::test(ModulesPage::class)
            ->set('confirmingUninstall', 'game-tables')
            ->set('confirmDeleteData', true)
            ->call('uninstallModule')
            ->assertNotified(Notification::make()
                ->title($uninstalled('Mesas de juego'))
                ->body(__('modules.filament.notifications.data_may_remain'))
                ->warning()
                ->persistent());

        $this->assertDatabaseHas('uninstalled_modules', ['name' => 'game-tables']);
    }

    private function emptyModule(string $name): string
    {
        $path = $this->modulesPath.'/'.$name;
        File::ensureDirectoryExists($path);
        File::put($path.'/module.json', json_encode(['name' => $name], JSON_THROW_ON_ERROR));

        return $path;
    }

    public function test_uninstall_without_confirming_module_is_noop(): void
    {
        $user = UserModel::factory()->admin()->create();

        $modulePath = $this->modulesPath.'/noop-module';
        File::makeDirectory($modulePath, 0755, true);
        File::put($modulePath.'/module.json', json_encode(['name' => 'noop-module'], JSON_THROW_ON_ERROR));

        ModuleModel::factory()->disabled()->create([
            'name' => 'noop-module',
            'path' => $modulePath,
        ]);

        $this->actingAs($user);

        // Call uninstallModule without setting confirmingUninstall
        Livewire::test(ModulesPage::class)
            ->call('uninstallModule');

        // Module should still exist
        $this->assertDatabaseHas('modules', ['name' => 'noop-module']);
        $this->assertTrue(File::isDirectory($modulePath));
    }
}
