<?php

declare(strict_types=1);

namespace Tests\Unit\Modules;

use App\Application\EventParticipants\Services\EventParticipantSourceRegistryInterface;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Modules\ModuleLoader;
use App\Modules\ModuleServiceProvider;
use Mockery;
use ReflectionMethod;
use Tests\Support\EventParticipants\FakeEventParticipantSource;
use Tests\TestCase;

final class ModuleLoaderEventParticipantSourcesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(EventParticipantSourceRegistryInterface::class)->clear();
    }

    public function test_registers_module_participant_sources_with_the_module_name(): void
    {
        $provider = new class($this->app) extends ModuleServiceProvider
        {
            public function moduleName(): string
            {
                return 'example-module';
            }

            public function registerEventParticipantSources(): array
            {
                return [FakeEventParticipantSource::class];
            }
        };

        $this->registerSources($provider);

        $this->assertSame(
            [FakeEventParticipantSource::class => 'example-module'],
            $this->app->make(EventParticipantSourceRegistryInterface::class)->all(),
        );
    }

    public function test_a_module_without_participant_sources_registers_nothing(): void
    {
        $provider = new class($this->app) extends ModuleServiceProvider
        {
            public function moduleName(): string
            {
                return 'example-module';
            }
        };

        $this->registerSources($provider);

        $this->assertSame([], $this->app->make(EventParticipantSourceRegistryInterface::class)->all());
    }

    private function registerSources(ModuleServiceProvider $provider): void
    {
        $loader = new ModuleLoader(
            $this->app,
            Mockery::mock(EnabledModulesResolverInterface::class),
        );

        (new ReflectionMethod($loader, 'registerProviderEventParticipantSources'))
            ->invoke($loader, $provider, $provider->moduleName());
    }
}
