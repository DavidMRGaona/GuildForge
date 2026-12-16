<?php

declare(strict_types=1);

namespace Tests\Unit\Modules;

use App\Application\Analytics\DTOs\UsageEventDefinitionDTO;
use App\Application\Analytics\Services\UsageEventCatalogInterface;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Modules\ModuleLoader;
use App\Modules\ModuleServiceProvider;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

final class ModuleLoaderUsageEventsTest extends TestCase
{
    public function test_module_usage_events_are_registered_under_the_module_name(): void
    {
        $provider = new class($this->app) extends ModuleServiceProvider
        {
            public function moduleName(): string
            {
                return 'example-module';
            }

            public function registerUsageEvents(): array
            {
                // @phpstan-ignore return.type (a module may return anything)
                return [
                    new UsageEventDefinitionDTO('example-module.thing.done', 'Cosa hecha'),
                    new UsageEventDefinitionDTO('other-module.thing.done', 'Ajena'),
                    'not a definition',
                ];
            }
        };

        $this->register($provider);

        $catalog = $this->app->make(UsageEventCatalogInterface::class);
        $this->assertNotNull($catalog->find('example-module.thing.done'));
        $this->assertNull($catalog->find('other-module.thing.done'));
    }

    public function test_a_module_without_usage_events_declares_nothing(): void
    {
        $provider = new class($this->app) extends ModuleServiceProvider
        {
            public function moduleName(): string
            {
                return 'example-module';
            }
        };

        $this->assertSame([], $provider->registerUsageEvents());
    }

    private function register(ModuleServiceProvider $provider): void
    {
        $loader = new ModuleLoader($this->app, Mockery::mock(EnabledModulesResolverInterface::class));

        (new ReflectionMethod($loader, 'registerProviderUsageEvents'))->invoke($loader, $provider, $provider->moduleName());
    }
}
