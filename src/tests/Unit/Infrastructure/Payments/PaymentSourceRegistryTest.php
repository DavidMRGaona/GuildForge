<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Payments;

use App\Application\Payments\Contracts\PaymentSourceInterface;
use App\Application\Payments\DTOs\PaymentSourceRegistrationDTO;
use App\Application\Payments\Services\PaymentSourceRegistryInterface;
use App\Infrastructure\Payments\PaymentSourceRegistry;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Tests\Support\Payments\FakePaymentSource;
use Tests\TestCase;

final class PaymentSourceRegistryTest extends TestCase
{
    private PaymentSourceRegistry $registry;

    private int $bindings = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = new PaymentSourceRegistry($this->app, new Repository(new ArrayStore));
    }

    public function test_the_registry_is_a_singleton(): void
    {
        $registry = $this->app->make(PaymentSourceRegistryInterface::class);

        $this->assertSame($registry, $this->app->make(PaymentSourceRegistryInterface::class));
    }

    public function test_a_module_source_is_found_by_type_with_its_module(): void
    {
        $class = $this->source('venue-bookings.booking');
        $this->registry->register($class, 'venue-bookings');

        $registration = $this->registry->find('venue-bookings.booking');
        $this->assertInstanceOf(PaymentSourceRegistrationDTO::class, $registration);
        $this->assertSame('venue-bookings.booking', $registration->type);
        $this->assertSame('venue-bookings', $registration->module);
        $this->assertSame($class, $registration->class);
        $this->assertNull($this->registry->find('venue-bookings.deposit'));
    }

    public function test_a_core_source_has_no_module(): void
    {
        $this->registry->register($this->source('core.sale'));

        $this->assertNull($this->registry->find('core.sale')?->module);
        $this->assertNotNull($this->registry->find('core.sale'));
    }

    public function test_the_registry_keeps_what_it_read_never_an_instance(): void
    {
        $built = 0;
        $this->app->bind('counted-payment-source', static function () use (&$built): PaymentSourceInterface {
            $built++;

            return new class extends FakePaymentSource
            {
                public function type(): string
                {
                    return 'memberships.fee';
                }
            };
        });
        $this->registry->register('counted-payment-source', 'memberships');

        $this->assertSame('counted-payment-source', $this->registry->find('memberships.fee')?->class);
        $this->registry->all();

        // Built once, only to check it: whoever reads payments builds its own
        $this->assertSame(1, $built);
    }

    public function test_sources_are_listed_by_type(): void
    {
        $this->registry->registerMany([
            $this->source('memberships.fee'),
            $this->source('memberships.donation'),
        ], 'memberships');

        $this->assertSame(['memberships.donation', 'memberships.fee'], array_map(
            static fn (PaymentSourceRegistrationDTO $registration): string => $registration->type,
            $this->registry->all(),
        ));
    }

    public function test_a_module_s_sources_are_forgotten_when_it_is_unregistered(): void
    {
        $this->registry->register($this->source('memberships.fee'), 'memberships');
        $this->registry->register($this->source('core.sale'));
        $this->registry->unregisterModule('memberships');

        $this->assertNull($this->registry->find('memberships.fee'));
        $this->assertNotNull($this->registry->find('core.sale'));
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function foreignTypes(): iterable
    {
        yield 'another module' => ['venue-bookings.booking', 'memberships'];
        yield 'the core, from a module' => ['core.sale', 'memberships'];
        yield 'a module, from the core' => ['memberships.fee', null];
        yield 'a module called core' => ['core.sale', 'core'];
        yield 'invalid' => ['Membership Fees', 'memberships'];
    }

    #[DataProvider('foreignTypes')]
    public function test_a_source_whose_type_is_not_its_owner_s_is_left_out_with_a_warning(string $type, ?string $module): void
    {
        $log = Log::spy();
        $this->registry->register($this->source($type), $module);

        $this->assertSame([], $this->registry->all());
        $log->shouldHaveReceived('warning')->once();
    }

    public function test_two_sources_with_the_same_type_are_both_left_out_with_a_warning(): void
    {
        $log = Log::spy();
        $this->registry->registerMany([$this->source('memberships.fee'), $this->source('memberships.fee')], 'memberships');
        $this->registry->register($this->source('memberships.donation'), 'memberships');

        $this->assertSame(['memberships.donation'], array_map(
            static fn (PaymentSourceRegistrationDTO $registration): string => $registration->type,
            $this->registry->all(),
        ));
        $log->shouldHaveReceived('warning')->once();
    }

    public function test_a_class_that_is_not_a_source_is_left_out(): void
    {
        $log = Log::spy();
        $this->registry->register(stdClass::class, 'memberships');

        $this->assertSame([], $this->registry->all());
        $log->shouldHaveReceived('warning')->once();
    }

    public function test_a_source_that_cannot_be_built_or_read_is_left_out_without_its_message(): void
    {
        $this->app->bind('unbuildable-payment-source', static fn () => throw new RuntimeException('secret@example.test'));
        $throwingType = new class extends FakePaymentSource
        {
            public function type(): string
            {
                throw new RuntimeException('secret@example.test');
            }
        };
        $log = Log::spy();

        $this->registry->registerMany(['unbuildable-payment-source', $throwingType::class], 'memberships');

        $this->assertSame([], $this->registry->all());
        $log->shouldHaveReceived('warning')->twice()->withArgs(
            static fn (string $message, array $context): bool => $context['exception'] === RuntimeException::class
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'secret@example.test'),
        );
    }

    public function test_a_type_with_two_sources_is_unavailable_not_gone(): void
    {
        Log::spy();
        $this->registry->registerMany([$this->source('memberships.fee'), $this->source('memberships.fee')], 'memberships');
        $this->registry->register($this->source('memberships.donation'), 'memberships');

        $this->assertTrue($this->registry->isUnavailable('memberships.fee'));
        $this->assertFalse($this->registry->isUnavailable('memberships.donation'));
        $this->assertFalse($this->registry->isUnavailable('venue-bookings.booking'));
    }

    public function test_a_source_refused_for_its_type_is_gone_not_unavailable(): void
    {
        Log::spy();
        $this->registry->register($this->source('venue-bookings.booking'), 'memberships');

        $this->assertFalse($this->registry->isUnavailable('venue-bookings.booking'));
    }

    public function test_a_source_that_failed_to_build_is_built_again_on_the_next_lookup(): void
    {
        $builds = 0;
        $this->app->bind('recovering-payment-source', static function () use (&$builds): PaymentSourceInterface {
            if (++$builds === 1) {
                throw new RuntimeException('down');
            }

            return new class extends FakePaymentSource
            {
                public function type(): string
                {
                    return 'memberships.fee';
                }
            };
        });
        $this->registry->register('recovering-payment-source', 'memberships');
        $this->registry->register($this->source('memberships.donation'), 'memberships');
        Log::spy();

        // Its type cannot be read yet: any type nobody offers may be its own
        $this->assertNull($this->registry->find('memberships.fee'));
        $this->assertTrue($this->registry->isUnavailable('memberships.fee'));
        $this->assertTrue($this->registry->isUnavailable('venue-bookings.booking'));
        $this->assertFalse($this->registry->isUnavailable('memberships.donation'));

        $this->assertNotNull($this->registry->find('memberships.fee'));
        $this->assertFalse($this->registry->isUnavailable('memberships.fee'));
        $this->assertFalse($this->registry->isUnavailable('venue-bookings.booking'));
        $this->assertSame(2, $builds);
    }

    public function test_a_class_registered_by_two_owners_keeps_the_first(): void
    {
        $class = $this->source('memberships.fee');
        $log = Log::spy();

        $this->registry->register($class, 'memberships');
        $this->registry->register($class, 'venue-bookings');

        $this->assertSame('memberships', $this->registry->find('memberships.fee')?->module);
        $log->shouldHaveReceived('warning')->once();
    }

    public function test_each_warning_is_logged_once_a_day(): void
    {
        $cache = new Repository(new ArrayStore);
        $log = Log::spy();
        $class = $this->source('Not Valid');

        foreach ([1, 2] as $request) {
            // A new registry per request, as in php-fpm, with the same cache
            $registry = new PaymentSourceRegistry($this->app, $cache);
            $registry->register($class, 'memberships');
            $registry->all();
        }

        $log->shouldHaveReceived('warning')->once();
    }

    private function source(string $type): string
    {
        $id = 'payment-source-'.(++$this->bindings);
        $this->app->bind($id, static fn (): PaymentSourceInterface => new class($type) extends FakePaymentSource
        {
            public function __construct(private readonly string $sourceType) {}

            public function type(): string
            {
                return $this->sourceType;
            }
        });

        return $id;
    }
}
