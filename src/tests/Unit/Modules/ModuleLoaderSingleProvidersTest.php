<?php

declare(strict_types=1);

namespace Tests\Unit\Modules;

use App\Application\Association\Fees\Contracts\FeeScheduleProviderInterface;
use App\Application\Association\Grants\Contracts\ReceivedGrantsProviderInterface;
use App\Application\Authorization\Contracts\AssociationMemberCountProviderInterface;
use App\Application\Authorization\Contracts\AssociationMemberHistoryProviderInterface;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Application\Modules\Services\SingleProviderRegistryInterface;
use App\Infrastructure\Modules\SingleProviders\UnreadableProviderHook;
use App\Modules\ModuleLoader;
use App\Modules\ModuleServiceProvider;
use Mockery;
use ReflectionMethod;
use RuntimeException;
use Tests\Support\Association\Fees\FakeFeeScheduleProvider;
use Tests\Support\Association\Grants\FakeReceivedGrantsProvider;
use Tests\Support\Authorization\FakeAssociationMemberCountProvider;
use Tests\Support\Authorization\FakeAssociationMemberHistoryProvider;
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

    public function test_registers_the_modules_association_member_history_provider_apart_from_the_count(): void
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

            public function registerAssociationMemberHistoryProvider(): string
            {
                throw new RuntimeException('Broken hook.');
            }
        };

        $registry = $this->app->make(SingleProviderRegistryInterface::class);
        $this->registerSingleProviders($provider);

        // Offered but broken: the history is unavailable, and the count goes on
        $this->assertSame(
            ['example-module' => UnreadableProviderHook::class],
            $registry->registrationsOf(AssociationMemberHistoryProviderInterface::class),
        );
        $this->assertSame(
            ['example-module' => FakeAssociationMemberCountProvider::class],
            $registry->registrationsOf(AssociationMemberCountProviderInterface::class),
        );

        $registry->clear();
        $this->registerSingleProviders(new class($this->app) extends ModuleServiceProvider
        {
            public function moduleName(): string
            {
                return 'example-module';
            }

            public function registerAssociationMemberHistoryProvider(): string
            {
                return FakeAssociationMemberHistoryProvider::class;
            }
        });

        $this->assertSame(
            ['example-module' => FakeAssociationMemberHistoryProvider::class],
            $registry->registrationsOf(AssociationMemberHistoryProviderInterface::class),
        );
    }

    public function test_registers_the_modules_received_grants_provider_and_a_hook_that_throws_leaves_it_offered_but_broken(): void
    {
        $registry = $this->app->make(SingleProviderRegistryInterface::class);
        $this->registerSingleProviders(new class($this->app) extends ModuleServiceProvider
        {
            public function moduleName(): string
            {
                return 'example-module';
            }

            public function registerReceivedGrantsProvider(): string
            {
                return FakeReceivedGrantsProvider::class;
            }
        });

        $this->assertSame(
            ['example-module' => FakeReceivedGrantsProvider::class],
            $registry->registrationsOf(ReceivedGrantsProviderInterface::class),
        );
        $this->assertSame([], $registry->registrationsOf(FeeScheduleProviderInterface::class));

        $registry->clear();
        $this->registerSingleProviders(new class($this->app) extends ModuleServiceProvider
        {
            public function moduleName(): string
            {
                return 'example-module';
            }

            public function registerReceivedGrantsProvider(): string
            {
                throw new RuntimeException('Broken hook.');
            }
        });

        $this->assertSame(
            ['example-module' => UnreadableProviderHook::class],
            $registry->registrationsOf(ReceivedGrantsProviderInterface::class),
        );
    }

    public function test_a_fee_schedule_hook_that_throws_keeps_the_member_count_and_leaves_the_fees_offered_but_broken(): void
    {
        $provider = new class($this->app) extends ModuleServiceProvider
        {
            public function moduleName(): string
            {
                return 'example-module';
            }

            public function registerFeeScheduleProvider(): string
            {
                throw new RuntimeException('Broken hook.');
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
        $this->assertSame(
            ['example-module' => UnreadableProviderHook::class],
            $registry->registrationsOf(FeeScheduleProviderInterface::class),
        );
    }

    public function test_a_member_count_hook_that_throws_keeps_the_fees_and_leaves_the_count_offered_but_broken(): void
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

            public function registerAssociationMemberCountProvider(): string
            {
                throw new RuntimeException('Broken hook.');
            }
        };

        $this->registerSingleProviders($provider);

        $registry = $this->app->make(SingleProviderRegistryInterface::class);
        $this->assertSame(
            ['example-module' => FakeFeeScheduleProvider::class],
            $registry->registrationsOf(FeeScheduleProviderInterface::class),
        );
        $this->assertSame(
            ['example-module' => UnreadableProviderHook::class],
            $registry->registrationsOf(AssociationMemberCountProviderInterface::class),
        );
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
        $this->assertSame([], $this->app->make(SingleProviderRegistryInterface::class)->registrationsOf(AssociationMemberHistoryProviderInterface::class));
        $this->assertSame([], $this->app->make(SingleProviderRegistryInterface::class)->registrationsOf(ReceivedGrantsProviderInterface::class));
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
