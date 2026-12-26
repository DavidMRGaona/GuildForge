<?php

declare(strict_types=1);

namespace Tests\Support\Association\Grants;

use App\Application\Association\Grants\Contracts\ReceivedGrantsProviderInterface;
use App\Application\Association\Grants\DTOs\ReceivedGrantDTO;
use App\Application\Modules\Services\SingleProviderRegistryInterface;
use Throwable;

/**
 * For tests of whatever reads the received grants (core#1026): makes a FakeReceivedGrantsProvider
 * the only provider, as if the module offering it were enabled, and returns it to change its answer
 * or check how often it was asked. Any provider registered before is forgotten, so the fake is never
 * one of two.
 *
 * Use it in a Tests\TestCase (or a ModuleTestCase), which gives `$this->app`. The reader asks which
 * modules are running when nobody offers the grants, so withoutReceivedGrants() needs a database.
 */
trait FakesReceivedGrants
{
    /**
     * @param  list<ReceivedGrantDTO>  $grants
     */
    protected function fakeReceivedGrants(array $grants = [], ?Throwable $failure = null, string $module = 'treasury'): FakeReceivedGrantsProvider
    {
        $provider = new FakeReceivedGrantsProvider($grants, $failure);
        $this->app->instance(FakeReceivedGrantsProvider::class, $provider);

        $registry = $this->app->make(SingleProviderRegistryInterface::class);
        $registry->forget(ReceivedGrantsProviderInterface::class);
        $registry->register(ReceivedGrantsProviderInterface::class, FakeReceivedGrantsProvider::class, $module);

        return $provider;
    }

    /**
     * Leaves the grants without a provider, as on a site without the module that keeps them.
     */
    protected function withoutReceivedGrants(): void
    {
        $this->app->make(SingleProviderRegistryInterface::class)->forget(ReceivedGrantsProviderInterface::class);
    }
}
