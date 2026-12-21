<?php

declare(strict_types=1);

namespace Tests\Unit\Modules;

use App\Application\Association\Fees\Contracts\FeeScheduleProviderInterface;
use App\Application\Authorization\Contracts\AssociationMemberCountProviderInterface;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Application\Modules\Services\SingleProviderRegistryInterface;
use App\Modules\ModuleLoader;
use App\Modules\ModuleServiceProvider;
use Mockery;
use ReflectionMethod;
use Tests\Support\Association\Fees\FakeFeeScheduleProvider;
use Tests\Support\Authorization\FakeAssociationMemberCountProvider;
use Tests\TestCase;

final class ModuleLoaderSingleProvidersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(SingleProviderRegistryInterface::class)->clear();
    }

    public function test_registers_the_modules_fee_schedule_provider_with_the_module_name(): void
    {
        $provider = new class($this->app) extends ModuleServiceProvider
        {
            public function moduleName(): string
            {
                return 'example-module';
            }

            public function registerFeeScheduleProvider(): string
            {
                return FakeFeeScheduleProvider::class;
            }
        };

        $this->registerSingleProviders($provider);

        $this->assertSame(
            ['example-module' => FakeFeeScheduleProvider::class],
            $this->app->make(SingleProviderRegistryInterface::class)->registrationsOf(FeeScheduleProviderInterface::class),
        );
    }

    public function test_registers_the_modules_association_member_count_provider_with_the_module_name(): void
    {
        $provider = new class($this->app) extends ModuleServiceProvider
        {
            public function moduleName(): string
            {
                return 'example-module';
            }

            public function registerAssociationMemberCountProvider(): string
            {
                return FakeAssociationMemberCountProvider::class;
            }
        };

        $this->registerSingleProviders($provider);

        $registry = $this->app->make(SingleProviderRegistryInterface::class);
        $this->assertSame(
            ['example-module' => FakeAssociationMemberCountProvider::class],
            $registry->registrationsOf(AssociationMemberCountProviderInterface::class),
        );
        $this->assertSame([], $registry->registrationsOf(FeeScheduleProviderInterface::class));
    }

    public function test_a_module_without_a_fee_schedule_provider_registers_nothing(): void
    {
        $provider = new class($this->app) extends ModuleServiceProvider
        {
            public function moduleName(): string
            {
                return 'example-module';
            }
        };

        $this->registerSingleProviders($provider);

        $this->assertSame([], $this->app->make(SingleProviderRegistryInterface::class)->registrationsOf(FeeScheduleProviderInterface::class));
        $this->assertSame([], $this->app->make(SingleProviderRegistryInterface::class)->registrationsOf(AssociationMemberCountProviderInterface::class));
    }

    private function registerSingleProviders(ModuleServiceProvider $provider): void
    {
        $loader = new ModuleLoader(
            $this->app,
            Mockery::mock(EnabledModulesResolverInterface::class),
        );

        (new ReflectionMethod($loader, 'registerProviderSingleProviders'))
            ->invoke($loader, $provider, $provider->moduleName());
    }
}
