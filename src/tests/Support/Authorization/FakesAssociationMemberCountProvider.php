<?php

declare(strict_types=1);

namespace Tests\Support\Authorization;

use App\Application\Authorization\Contracts\AssociationMemberCountProviderInterface;
use App\Application\Modules\Services\SingleProviderRegistryInterface;
use Throwable;

/**
 * For tests of whatever reads the association member count (core#1017): makes a
 * FakeAssociationMemberCountProvider the only provider, as if the module keeping the members
 * register were enabled, and returns it to check how often it was asked. Any provider registered
 * before is forgotten, so the fake is never one of two.
 *
 * Use it in a Tests\TestCase (or a ModuleTestCase), which gives `$this->app`. To stand for the
 * reader itself, bind FakeAssociationMemberCount over AssociationMemberCountInterface instead.
 */
trait FakesAssociationMemberCountProvider
{
    protected function fakeAssociationMemberCountProvider(int $count = 0, ?Throwable $failure = null, string $module = 'memberships'): FakeAssociationMemberCountProvider
    {
        $provider = new FakeAssociationMemberCountProvider($count, $failure);
        $this->app->instance(FakeAssociationMemberCountProvider::class, $provider);

        $registry = $this->app->make(SingleProviderRegistryInterface::class);
        $registry->forget(AssociationMemberCountProviderInterface::class);
        $registry->register(AssociationMemberCountProviderInterface::class, FakeAssociationMemberCountProvider::class, $module);

        return $provider;
    }

    /**
     * Leaves the count without a provider, as on a site without the module that keeps the register:
     * the holders of the association member role are counted then.
     */
    protected function withoutAssociationMemberCountProvider(): void
    {
        $this->app->make(SingleProviderRegistryInterface::class)->forget(AssociationMemberCountProviderInterface::class);
    }
}
