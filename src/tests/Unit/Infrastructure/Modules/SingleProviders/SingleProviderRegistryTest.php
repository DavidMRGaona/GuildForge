<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Modules\SingleProviders;

use App\Application\Association\Fees\Contracts\FeeScheduleProviderInterface;
use App\Application\Modules\Services\SingleProviderRegistryInterface;
use App\Infrastructure\Modules\SingleProviders\SingleProviderRegistry;
use Tests\Support\Association\Fees\FakeFeeScheduleProvider;
use Tests\Support\Modules\SingleProviders\ExampleCountProviderInterface;
use Tests\Support\Modules\SingleProviders\FixedExampleCountProvider;
use Tests\TestCase;

final class SingleProviderRegistryTest extends TestCase
{
    public function test_it_is_one_registry_for_the_whole_application(): void
    {
        $this->assertSame(
            $this->app->make(SingleProviderRegistryInterface::class),
            $this->app->make(SingleProviderRegistryInterface::class),
        );
    }

    public function test_it_keeps_each_contracts_classes_by_module_sorted_by_module(): void
    {
        $registry = new SingleProviderRegistry;

        $registry->register(FeeScheduleProviderInterface::class, FakeFeeScheduleProvider::class, 'zeta');
        $registry->register(FeeScheduleProviderInterface::class, FakeFeeScheduleProvider::class, 'memberships');
        $registry->register(ExampleCountProviderInterface::class, FixedExampleCountProvider::class, 'other');

        $this->assertSame(
            ['memberships' => FakeFeeScheduleProvider::class, 'zeta' => FakeFeeScheduleProvider::class],
            $registry->registrationsOf(FeeScheduleProviderInterface::class),
        );
        $this->assertSame(
            ['other' => FixedExampleCountProvider::class],
            $registry->registrationsOf(ExampleCountProviderInterface::class),
        );
    }

    public function test_a_module_registering_again_replaces_its_own_class(): void
    {
        $registry = new SingleProviderRegistry;

        $registry->register(ExampleCountProviderInterface::class, 'Old\\Provider', 'memberships');
        $registry->register(ExampleCountProviderInterface::class, FixedExampleCountProvider::class, 'memberships');

        $this->assertSame(
            ['memberships' => FixedExampleCountProvider::class],
            $registry->registrationsOf(ExampleCountProviderInterface::class),
        );
    }

    public function test_a_contract_nobody_offers_has_no_registrations(): void
    {
        $this->assertSame([], (new SingleProviderRegistry)->registrationsOf(FeeScheduleProviderInterface::class));
    }

    public function test_one_contract_can_be_forgotten_keeping_the_others(): void
    {
        $registry = new SingleProviderRegistry;
        $registry->register(FeeScheduleProviderInterface::class, FakeFeeScheduleProvider::class, 'memberships');
        $registry->register(ExampleCountProviderInterface::class, FixedExampleCountProvider::class, 'memberships');

        $registry->forget(FeeScheduleProviderInterface::class);

        $this->assertSame([], $registry->registrationsOf(FeeScheduleProviderInterface::class));
        $this->assertSame(['memberships' => FixedExampleCountProvider::class], $registry->registrationsOf(ExampleCountProviderInterface::class));
    }

    public function test_a_module_can_be_forgotten_and_everything_cleared(): void
    {
        $registry = new SingleProviderRegistry;
        $registry->register(FeeScheduleProviderInterface::class, FakeFeeScheduleProvider::class, 'memberships');
        $registry->register(ExampleCountProviderInterface::class, FixedExampleCountProvider::class, 'memberships');
        $registry->register(ExampleCountProviderInterface::class, FixedExampleCountProvider::class, 'other');

        $registry->unregisterModule('memberships');

        $this->assertSame([], $registry->registrationsOf(FeeScheduleProviderInterface::class));
        $this->assertSame(['other' => FixedExampleCountProvider::class], $registry->registrationsOf(ExampleCountProviderInterface::class));

        $registry->clear();

        $this->assertSame([], $registry->registrationsOf(ExampleCountProviderInterface::class));
    }
}
