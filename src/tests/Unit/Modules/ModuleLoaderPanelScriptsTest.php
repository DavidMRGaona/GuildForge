<?php

declare(strict_types=1);

namespace Tests\Unit\Modules;

use App\Application\Modules\DTOs\PanelScriptDTO;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Application\Modules\Services\ModulePanelScriptsInterface;
use App\Modules\ModuleLoader;
use App\Modules\ModuleServiceProvider;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

final class ModuleLoaderPanelScriptsTest extends TestCase
{
    public function test_the_panel_scripts_a_module_declares_reach_the_panel_under_its_name(): void
    {
        $declared = [new PanelScriptDTO('resources/js/panel/scanner.ts', ['Modules\\Example\\Pages\\Scan'])];
        $scripts = Mockery::mock(ModulePanelScriptsInterface::class);
        $scripts->shouldReceive('register')->once()->with('example-module', $declared);
        $this->app->instance(ModulePanelScriptsInterface::class, $scripts);

        $provider = new class($this->app) extends ModuleServiceProvider
        {
            /** @var list<PanelScriptDTO> */
            public static array $scripts = [];

            public function moduleName(): string
            {
                return 'example-module';
            }

            public function registerPanelScripts(): array
            {
                return self::$scripts;
            }
        };
        $provider::$scripts = $declared;

        $this->registerPanelScripts($provider);
    }

    public function test_a_module_without_panel_scripts_registers_nothing(): void
    {
        $scripts = Mockery::mock(ModulePanelScriptsInterface::class);
        $scripts->shouldNotReceive('register');
        $this->app->instance(ModulePanelScriptsInterface::class, $scripts);

        $provider = new class($this->app) extends ModuleServiceProvider
        {
            public function moduleName(): string
            {
                return 'example-module';
            }
        };

        $this->assertSame([], $provider->registerPanelScripts());
        $this->registerPanelScripts($provider);
    }

    private function registerPanelScripts(ModuleServiceProvider $provider): void
    {
        $loader = new ModuleLoader(
            $this->app,
            Mockery::mock(EnabledModulesResolverInterface::class),
        );

        (new ReflectionMethod($loader, 'registerProviderPanelScripts'))
            ->invoke($loader, $provider, $provider->moduleName());
    }
}
