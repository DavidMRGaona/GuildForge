<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Modules\SingleProviders;

use App\Infrastructure\Modules\SingleProviders\SingleProvider;
use App\Infrastructure\Modules\SingleProviders\SingleProviderRegistry;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use stdClass;
use Tests\Support\Modules\SingleProviders\ExampleCountProviderInterface;
use Tests\Support\Modules\SingleProviders\FixedExampleCountProvider;
use Tests\TestCase;

final class SingleProviderTest extends TestCase
{
    private SingleProviderRegistry $registry;

    private Repository $cache;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = new SingleProviderRegistry;
        $this->cache = new Repository(new ArrayStore);
    }

    public function test_without_a_provider_there_is_nothing_and_nothing_is_warned(): void
    {
        $log = Log::spy();

        $this->assertNull($this->provider()->resolve());
        $log->shouldNotHaveReceived('warning');
    }

    public function test_it_tells_a_contract_nobody_offers_from_one_whose_provider_is_broken(): void
    {
        $this->assertFalse($this->provider()->isOffered());

        $this->registry->register(ExampleCountProviderInterface::class, stdClass::class, 'example-module');

        $this->assertTrue($this->provider()->isOffered());
        $this->assertNull($this->provider()->resolve());

        $this->registry->register(ExampleCountProviderInterface::class, FixedExampleCountProvider::class, 'example-module');
        $this->registry->register(ExampleCountProviderInterface::class, FixedExampleCountProvider::class, 'other-module');

        $this->assertTrue($this->provider()->isOffered());
        $this->assertNull($this->provider()->resolve());
    }

    public function test_the_one_provider_is_built_from_the_container_on_every_call(): void
    {
        $this->registry->register(ExampleCountProviderInterface::class, FixedExampleCountProvider::class, 'example-module');
        $provider = $this->provider();

        $first = $provider->resolve();
        $second = $provider->resolve();

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertInstanceOf(FixedExampleCountProvider::class, $first->instance);
        $this->assertSame(7, $first->instance->count());
        $this->assertSame(FixedExampleCountProvider::class, $first->class);
        $this->assertSame('example-module', $first->module);
        $this->assertNotSame($first->instance, $second->instance);
    }

    public function test_two_providers_leave_the_contract_without_any_and_warn_naming_both(): void
    {
        $this->registry->register(ExampleCountProviderInterface::class, FixedExampleCountProvider::class, 'zeta');
        $this->registry->register(ExampleCountProviderInterface::class, FixedExampleCountProvider::class, 'alpha');
        $log = Log::spy();

        $this->assertNull($this->provider()->resolve());

        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $message === 'Example count could not be read'
                && $context === [
                    'contract' => ExampleCountProviderInterface::class,
                    'providers' => 'alpha: '.FixedExampleCountProvider::class.', zeta: '.FixedExampleCountProvider::class,
                    'reason' => 'several_providers',
                ],
        );
    }

    public function test_a_class_that_does_not_exist_is_no_provider_and_is_warned_without_its_message(): void
    {
        $this->registry->register(ExampleCountProviderInterface::class, 'Modules\\Missing\\CountProvider', 'example-module');
        $log = Log::spy();

        $this->assertNull($this->provider()->resolve());

        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['provider'] === 'Modules\\Missing\\CountProvider'
                && $context['module'] === 'example-module'
                && $context['contract'] === ExampleCountProviderInterface::class
                && $context['reason'] === 'unbuildable'
                && isset($context['exception'])
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'does not exist'),
        );
    }

    public function test_a_provider_whose_construction_throws_is_unbuildable(): void
    {
        $this->registry->register(ExampleCountProviderInterface::class, FixedExampleCountProvider::class, 'example-module');
        $this->app->bind(FixedExampleCountProvider::class, static fn (): never => throw new RuntimeException('secret@example.org'));
        $log = Log::spy();

        $this->assertNull($this->provider()->resolve());

        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'unbuildable'
                && $context['exception'] === RuntimeException::class
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'secret@example.org'),
        );
    }

    public function test_a_class_that_does_not_implement_the_contract_is_no_provider(): void
    {
        $this->registry->register(ExampleCountProviderInterface::class, stdClass::class, 'example-module');
        $log = Log::spy();

        $this->assertNull($this->provider()->resolve());

        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context === [
                'contract' => ExampleCountProviderInterface::class,
                'provider' => stdClass::class,
                'module' => 'example-module',
                'reason' => 'not_a_provider',
            ],
        );
    }

    public function test_a_problem_is_warned_once_a_day_even_from_another_request(): void
    {
        $this->registry->register(ExampleCountProviderInterface::class, stdClass::class, 'example-module');
        $log = Log::spy();

        $this->provider()->resolve();
        $this->provider()->resolve();

        $log->shouldHaveReceived('warning')->once();
    }

    public function test_the_caller_warns_its_own_problems_in_the_same_shape(): void
    {
        $this->registry->register(ExampleCountProviderInterface::class, FixedExampleCountProvider::class, 'example-module');
        $provider = $this->provider();
        $resolved = $provider->resolve();
        $this->assertNotNull($resolved);
        $log = Log::spy();

        $provider->warn($resolved, 'threw', new RuntimeException('secret@example.org'));

        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $message === 'Example count could not be read'
                && $context === [
                    'contract' => ExampleCountProviderInterface::class,
                    'provider' => FixedExampleCountProvider::class,
                    'module' => 'example-module',
                    'reason' => 'threw',
                    'exception' => RuntimeException::class,
                ],
        );
    }

    /**
     * @return SingleProvider<ExampleCountProviderInterface>
     */
    private function provider(): SingleProvider
    {
        return new SingleProvider(
            ExampleCountProviderInterface::class,
            $this->registry,
            $this->app,
            new DailyWarnings('example_count:warned:', fn (): Repository => $this->cache),
            'Example count could not be read',
        );
    }
}
