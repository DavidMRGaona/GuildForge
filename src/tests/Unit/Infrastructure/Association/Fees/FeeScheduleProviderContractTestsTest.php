<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Association\Fees;

use App\Application\Association\Fees\Contracts\FeeScheduleProviderInterface;
use App\Application\Association\Fees\DTOs\CurrentFeeDTO;
use App\Domain\Association\Fees\FeePeriod;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Support\Association\Fees\FakeFeeScheduleProvider;
use Tests\Support\Association\Fees\FakesFeeSchedule;
use Tests\Support\Association\Fees\FeeScheduleProviderContractTests;
use Tests\TestCase;

/**
 * The contract tests modules run, run here against the fake, so they are known to pass for a
 * provider that keeps the contract.
 */
final class FeeScheduleProviderContractTestsTest extends TestCase
{
    use FakesFeeSchedule;
    use FeeScheduleProviderContractTests;
    use LazilyRefreshDatabase;

    private FakeFeeScheduleProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = $this->fakeFeeSchedule(module: 'example-module');
    }

    protected function feeScheduleProvider(): FeeScheduleProviderInterface
    {
        return $this->app->make(FakeFeeScheduleProvider::class);
    }

    protected function feeScheduleProviderOwner(): string
    {
        return 'example-module';
    }

    protected function createCurrentFee(): void
    {
        $this->provider->fees[] = new CurrentFeeDTO('Cuota anual', 3000, 'EUR', FeePeriod::CalendarYear);
    }

    protected function createFeeNotInForce(): void
    {
        // The fake lists only what it was given: a fee no longer in force is simply not there
    }
}
