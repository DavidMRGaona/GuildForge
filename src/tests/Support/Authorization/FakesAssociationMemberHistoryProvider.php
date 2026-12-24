<?php

declare(strict_types=1);

namespace Tests\Support\Authorization;

use App\Application\Authorization\Contracts\AssociationMemberHistoryProviderInterface;
use App\Application\Modules\Services\SingleProviderRegistryInterface;

/**
 * For tests of whatever reads the association member history (core#1022): makes a
 * FakeAssociationMemberHistoryProvider the only provider, as if the module keeping the members
 * register were enabled, and returns it to give it its records. Any provider registered before is
 * forgotten.
 *
 * Use it in a Tests\TestCase (or a ModuleTestCase), which gives `$this->app`. To stand for the
 * reader itself, bind FakeAssociationMemberHistory over AssociationMemberHistoryInterface instead.
 */
trait FakesAssociationMemberHistoryProvider
{
    protected function fakeAssociationMemberHistoryProvider(string $module = 'memberships'): FakeAssociationMemberHistoryProvider
    {
        $provider = new FakeAssociationMemberHistoryProvider;
        $this->app->instance(FakeAssociationMemberHistoryProvider::class, $provider);

        $registry = $this->app->make(SingleProviderRegistryInterface::class);
        $registry->forget(AssociationMemberHistoryProviderInterface::class);
        $registry->register(AssociationMemberHistoryProviderInterface::class, FakeAssociationMemberHistoryProvider::class, $module);

        return $provider;
    }

    /**
     * Leaves the history without a provider. The role and its history answer only when no module
     * counts today's members either (withoutAssociationMemberCountProvider()).
     */
    protected function withoutAssociationMemberHistoryProvider(): void
    {
        $this->app->make(SingleProviderRegistryInterface::class)->forget(AssociationMemberHistoryProviderInterface::class);
    }
}
