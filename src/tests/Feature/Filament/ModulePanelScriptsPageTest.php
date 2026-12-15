<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Application\Modules\DTOs\PanelScriptDTO;
use App\Application\Modules\Services\ModulePanelScriptsInterface;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Infrastructure\Modules\Services\ModulePanelScripts;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * A module script reaches the panel pages that ask for it, and no other (core#946).
 */
final class ModulePanelScriptsPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string TAG = '<script type="module" src="/build/modules/example-module/Ab12Cd34.js"></script>';

    private string $builds;

    protected function setUp(): void
    {
        parent::setUp();

        $this->builds = sys_get_temp_dir().'/panel-scripts-page-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->builds.'/example-module');
        File::put($this->builds.'/example-module/manifest.json', (string) json_encode([
            'resources/js/panel/scanner.ts' => ['file' => 'Ab12Cd34.js', 'isEntry' => true],
        ]));

        $scripts = new ModulePanelScripts($this->builds, $this->builds.'/hot');
        $scripts->register('example-module', [new PanelScriptDTO('resources/js/panel/scanner.ts', [Dashboard::class])]);
        $this->app->instance(ModulePanelScriptsInterface::class, $scripts);

        $this->actingAs(UserModel::factory()->admin()->create());
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->builds);

        parent::tearDown();
    }

    public function test_the_page_that_asks_for_the_script_loads_it(): void
    {
        $this->get(Dashboard::getUrl())
            ->assertOk()
            ->assertSee(self::TAG, escape: false);
    }

    public function test_another_page_does_not_load_it(): void
    {
        $this->get(ListUsers::getUrl())
            ->assertOk()
            ->assertDontSee('/build/modules/example-module/', escape: false);
    }

    public function test_the_panel_binds_the_module_scripts_once_per_process(): void
    {
        $this->assertTrue($this->app->isShared(ModulePanelScriptsInterface::class));
    }
}
