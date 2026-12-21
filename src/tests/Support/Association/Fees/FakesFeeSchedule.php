<?php

declare(strict_types=1);

namespace Tests\Support\Association\Fees;

use App\Application\Association\Fees\Contracts\FeeScheduleProviderInterface;
use App\Application\Association\Fees\DTOs\CurrentFeeDTO;
use App\Application\Modules\Services\SingleProviderRegistryInterface;
use Throwable;

/**
 * For tests of whatever reads the fee schedule (core#1018): makes a FakeFeeScheduleProvider the
 * only provider, as if the module offering it were enabled, and returns it to check how often it
 * was asked. Any provider registered before is forgotten, so the fake is never one of two.
 *
 * Use it in a Tests\TestCase (or a ModuleTestCase), which gives `$this->app`.
 */
trait FakesFeeSchedule
{
    /**
     * @param  list<CurrentFeeDTO>  $fees
     */
    protected function fakeFeeSchedule(array $fees = [], ?Throwable $failure = null, string $module = 'memberships'): FakeFeeScheduleProvider
    {
        $provider = new FakeFeeScheduleProvider($fees, $failure);
        $this->app->instance(FakeFeeScheduleProvider::class, $provider);

        $registry = $this->app->make(SingleProviderRegistryInterface::class);
        $registry->forget(FeeScheduleProviderInterface::class);
        $registry->register(FeeScheduleProviderInterface::class, FakeFeeScheduleProvider::class, $module);

        return $provider;
    }

    /**
     * Leaves the fee schedule without a provider, as on a site without the module that offers it.
     */
    protected function withoutFeeSchedule(): void
    {
        $this->app->make(SingleProviderRegistryInterface::class)->forget(FeeScheduleProviderInterface::class);
    }
}
