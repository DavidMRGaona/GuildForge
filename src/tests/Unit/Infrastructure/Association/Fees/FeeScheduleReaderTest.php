<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Association\Fees;

use App\Application\Association\Fees\Contracts\FeeScheduleProviderInterface;
use App\Application\Association\Fees\DTOs\CurrentFeeDTO;
use App\Application\Association\Fees\Enums\FeeScheduleOutcome;
use App\Application\Association\Fees\Services\FeeScheduleInterface;
use App\Application\Modules\Services\SingleProviderRegistryInterface;
use App\Domain\Association\Fees\FeePeriod;
use App\Infrastructure\Association\Fees\FeeScheduleReader;
use App\Infrastructure\Modules\SingleProviders\SingleProvider;
use App\Infrastructure\Modules\SingleProviders\SingleProviderRegistry;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use stdClass;
use Tests\Support\Association\Fees\FakeFeeScheduleProvider;
use Tests\Support\Association\Fees\FakesFeeSchedule;
use Tests\TestCase;
use TypeError;

final class FeeScheduleReaderTest extends TestCase
{
    use FakesFeeSchedule;

    private SingleProviderRegistry $registry;

    private Repository $cache;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = new SingleProviderRegistry;
        $this->cache = new Repository(new ArrayStore);
    }

    public function test_the_reader_is_bound_once_per_request_or_job(): void
    {
        $reader = $this->app->make(FeeScheduleInterface::class);

        $this->assertSame($reader, $this->app->make(FeeScheduleInterface::class));
        $this->app->forgetScopedInstances();
        $this->assertNotSame($reader, $this->app->make(FeeScheduleInterface::class));
    }

    public function test_without_a_module_offering_fees_they_are_unavailable_and_nothing_is_warned(): void
    {
        $log = Log::spy();

        $result = $this->reader()->currentFees();

        $this->assertSame(FeeScheduleOutcome::Unavailable, $result->outcome);
        $this->assertFalse($result->isRead());
        $this->assertSame([], $result->fees);
        $log->shouldNotHaveReceived('warning');
    }

    public function test_the_providers_fees_are_read_in_its_order(): void
    {
        $fees = [
            new CurrentFeeDTO('Cuota anual', 3000, 'EUR', FeePeriod::CalendarYear),
            new CurrentFeeDTO('Cuota reducida', 1500, 'EUR', FeePeriod::CalendarYear, 'Estudiante'),
        ];
        $provider = $this->offer(new FakeFeeScheduleProvider($fees));

        $result = $this->reader()->currentFees();

        $this->assertSame(FeeScheduleOutcome::Read, $result->outcome);
        $this->assertTrue($result->isRead());
        $this->assertSame($fees, $result->fees);
        $this->assertSame(1, $provider->calls);
    }

    public function test_a_provider_without_fees_is_read_as_no_fees(): void
    {
        $this->offer(new FakeFeeScheduleProvider);

        $result = $this->reader()->currentFees();

        $this->assertTrue($result->isRead());
        $this->assertSame([], $result->fees);
    }

    public function test_two_providers_leave_the_fees_unavailable_without_asking_either(): void
    {
        $provider = $this->offer(new FakeFeeScheduleProvider([new CurrentFeeDTO('Cuota anual', 3000, 'EUR', FeePeriod::CalendarYear)]));
        $this->registry->register(FeeScheduleProviderInterface::class, FakeFeeScheduleProvider::class, 'other-module');
        $log = Log::spy();

        $this->assertSame(FeeScheduleOutcome::Unavailable, $this->reader()->currentFees()->outcome);

        $this->assertSame(0, $provider->calls);
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $message === 'The fee schedule could not be read'
                && $context['reason'] === 'several_providers',
        );
    }

    public function test_a_provider_that_throws_leaves_the_fees_unavailable_and_is_warned_without_its_message(): void
    {
        $this->offer(new FakeFeeScheduleProvider(failure: new RuntimeException('secret@example.org')));
        $log = Log::spy();

        $result = $this->reader()->currentFees();

        $this->assertSame(FeeScheduleOutcome::Unavailable, $result->outcome);
        $this->assertSame([], $result->fees);
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context === [
                'contract' => FeeScheduleProviderInterface::class,
                'provider' => FakeFeeScheduleProvider::class,
                'module' => 'memberships',
                'reason' => 'threw',
                'exception' => RuntimeException::class,
            ],
        );
    }

    public function test_a_provider_building_an_invalid_fee_breaks_the_contract(): void
    {
        $this->app->bind(FakeFeeScheduleProvider::class, static fn (): FakeFeeScheduleProvider => new class extends FakeFeeScheduleProvider
        {
            public function currentFees(): array
            {
                return [new CurrentFeeDTO('Cuota anual', -100, 'EUR', FeePeriod::CalendarYear)];
            }
        });
        $this->registry->register(FeeScheduleProviderInterface::class, FakeFeeScheduleProvider::class, 'memberships');
        $log = Log::spy();

        $this->assertSame(FeeScheduleOutcome::Unavailable, $this->reader()->currentFees()->outcome);

        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'broke_contract'
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), '-100'),
        );
    }

    public function test_a_provider_passing_a_fee_the_wrong_types_breaks_the_contract(): void
    {
        $this->app->bind(FakeFeeScheduleProvider::class, static fn (): FakeFeeScheduleProvider => new class extends FakeFeeScheduleProvider
        {
            public function currentFees(): array
            {
                $amount = '30,00';

                /** @phpstan-ignore argument.type (what a careless provider could pass) */
                return [new CurrentFeeDTO('Cuota anual', $amount, 'EUR', FeePeriod::CalendarYear)];
            }
        });
        $this->registry->register(FeeScheduleProviderInterface::class, FakeFeeScheduleProvider::class, 'memberships');
        $log = Log::spy();

        $this->assertSame(FeeScheduleOutcome::Unavailable, $this->reader()->currentFees()->outcome);

        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'broke_contract'
                && $context['exception'] === TypeError::class,
        );
    }

    public function test_a_type_error_of_the_provider_itself_is_a_throw_not_a_broken_contract(): void
    {
        $this->app->bind(FakeFeeScheduleProvider::class, static fn (): FakeFeeScheduleProvider => new class extends FakeFeeScheduleProvider
        {
            public function currentFees(): array
            {
                $amount = '30,00';

                /** @phpstan-ignore argument.type (a provider failing on its own) */
                return [new CurrentFeeDTO('Cuota anual', intdiv($amount, 100), 'EUR', FeePeriod::CalendarYear)];
            }
        });
        $this->registry->register(FeeScheduleProviderInterface::class, FakeFeeScheduleProvider::class, 'memberships');
        $log = Log::spy();

        $this->assertSame(FeeScheduleOutcome::Unavailable, $this->reader()->currentFees()->outcome);

        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'threw',
        );
    }

    public function test_a_provider_answering_something_other_than_fees_breaks_the_contract(): void
    {
        $this->app->bind(FakeFeeScheduleProvider::class, static fn (): FakeFeeScheduleProvider => new class extends FakeFeeScheduleProvider
        {
            public function currentFees(): array
            {
                /** @phpstan-ignore return.type (what a careless provider could answer) */
                return [new stdClass];
            }
        });
        $this->registry->register(FeeScheduleProviderInterface::class, FakeFeeScheduleProvider::class, 'memberships');
        $log = Log::spy();

        $this->assertSame(FeeScheduleOutcome::Unavailable, $this->reader()->currentFees()->outcome);

        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'broke_contract',
        );
    }

    public function test_fees_keyed_by_anything_but_their_position_break_the_contract(): void
    {
        $this->app->bind(FakeFeeScheduleProvider::class, static fn (): FakeFeeScheduleProvider => new class extends FakeFeeScheduleProvider
        {
            public function currentFees(): array
            {
                /** @phpstan-ignore return.type (what a careless provider could answer) */
                return ['annual' => new CurrentFeeDTO('Cuota anual', 3000, 'EUR', FeePeriod::CalendarYear)];
            }
        });
        $this->registry->register(FeeScheduleProviderInterface::class, FakeFeeScheduleProvider::class, 'memberships');

        $this->assertSame(FeeScheduleOutcome::Unavailable, $this->reader()->currentFees()->outcome);
    }

    public function test_a_registered_class_that_does_not_exist_or_is_no_provider_leaves_the_fees_unavailable(): void
    {
        $this->registry->register(FeeScheduleProviderInterface::class, 'Modules\\Missing\\FeeProvider', 'memberships');
        $this->assertSame(FeeScheduleOutcome::Unavailable, $this->reader()->currentFees()->outcome);

        $this->registry->clear();
        $this->registry->register(FeeScheduleProviderInterface::class, stdClass::class, 'memberships');
        $this->assertSame(FeeScheduleOutcome::Unavailable, $this->reader()->currentFees()->outcome);
    }

    public function test_a_failure_is_warned_once_a_day(): void
    {
        $this->offer(new FakeFeeScheduleProvider(failure: new RuntimeException('down')));
        $log = Log::spy();

        $this->reader()->currentFees();
        $this->reader()->currentFees();

        $log->shouldHaveReceived('warning')->once();
    }

    public function test_the_bound_reader_reads_the_fake_that_tests_put_in_place(): void
    {
        $fee = new CurrentFeeDTO('Cuota anual', 3000, 'EUR', FeePeriod::CalendarYear);
        $this->app->make(SingleProviderRegistryInterface::class)
            ->register(FeeScheduleProviderInterface::class, 'Modules\\Earlier\\FeeProvider', 'earlier-module');

        $provider = $this->fakeFeeSchedule([$fee]);
        $result = $this->app->make(FeeScheduleInterface::class)->currentFees();

        $this->assertTrue($result->isRead());
        $this->assertSame([$fee], $result->fees);
        $this->assertSame(1, $provider->calls);

        $this->withoutFeeSchedule();
        $this->app->forgetScopedInstances();

        $this->assertFalse($this->app->make(FeeScheduleInterface::class)->currentFees()->isRead());
    }

    private function offer(FakeFeeScheduleProvider $provider): FakeFeeScheduleProvider
    {
        $this->app->instance(FakeFeeScheduleProvider::class, $provider);
        $this->registry->register(FeeScheduleProviderInterface::class, FakeFeeScheduleProvider::class, 'memberships');

        return $provider;
    }

    private function reader(): FeeScheduleReader
    {
        return new FeeScheduleReader(new SingleProvider(
            FeeScheduleProviderInterface::class,
            $this->registry,
            $this->app,
            new DailyWarnings(FeeScheduleReader::WARNING_PREFIX, fn (): Repository => $this->cache),
            FeeScheduleReader::WARNING_MESSAGE,
        ));
    }
}
