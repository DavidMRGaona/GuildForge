<?php

declare(strict_types=1);

namespace Tests\Unit\Modules;

use App\Application\Analytics\Services\PublicMiddlewareRegistryInterface;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Modules\ModuleLoader;
use App\Modules\ModuleServiceProvider;
use Mockery;
use ReflectionMethod;
use RuntimeException;
use Tests\Support\Analytics\UnclassifiedMiddleware;
use Tests\TestCase;

final class ModuleLoaderPublicMiddlewareTest extends TestCase
{
    public function test_a_module_declares_nothing_by_default(): void
    {
        $this->assertSame([], $this->provider([])->publicMiddleware());
    }

    public function test_the_declared_middleware_reach_the_registry_under_the_module(): void
    {
        $registry = Mockery::mock(PublicMiddlewareRegistryInterface::class);
        $registry->shouldReceive('registerMany')->once()->with([UnclassifiedMiddleware::class], 'example-module', 'Tests\Support\Analytics');
        $this->app->instance(PublicMiddlewareRegistryInterface::class, $registry);

        $this->register($this->provider([UnclassifiedMiddleware::class]));
    }

    public function test_a_module_that_declares_nothing_registers_nothing(): void
    {
        $registry = Mockery::mock(PublicMiddlewareRegistryInterface::class);
        $registry->shouldNotReceive('registerMany');
        $this->app->instance(PublicMiddlewareRegistryInterface::class, $registry);

        $this->register($this->provider([]));
    }

    public function test_a_declaration_that_throws_counts_as_nothing_declared(): void
    {
        $registry = Mockery::mock(PublicMiddlewareRegistryInterface::class);
        $registry->shouldNotReceive('registerMany');
        $registry->shouldReceive('unreadable')->once()->with('example-module', RuntimeException::class);
        $this->app->instance(PublicMiddlewareRegistryInterface::class, $registry);

        $this->register($this->provider(null));
    }

    public function test_a_module_that_is_not_enabled_declares_nothing(): void
    {
        $resolver = Mockery::mock(EnabledModulesResolverInterface::class);
        $resolver->shouldReceive('modules')->andReturn([]);
        $registry = Mockery::mock(PublicMiddlewareRegistryInterface::class);
        $registry->shouldNotReceive('registerMany');
        $this->app->instance(PublicMiddlewareRegistryInterface::class, $registry);

        // A disabled module is never booted, so its provider is never asked
        (new ModuleLoader($this->app, $resolver))->boot();
    }

    /**
     * @param  list<class-string>|null  $declared  null: the method throws
     */
    private function provider(?array $declared): ModuleServiceProvider
    {
        $provider = new class($this->app) extends ModuleServiceProvider
        {
            /** @var list<class-string>|null */
            public static ?array $declared = [];

            public function moduleName(): string
            {
                return 'example-module';
            }

            public function publicMiddleware(): array
            {
                return self::$declared ?? throw new RuntimeException('broken');
            }
        };
        $provider::$declared = $declared;

        return $provider;
    }

    private function register(ModuleServiceProvider $provider): void
    {
        $loader = new ModuleLoader($this->app, Mockery::mock(EnabledModulesResolverInterface::class));

        (new ReflectionMethod($loader, 'registerProviderPublicMiddleware'))
            ->invoke($loader, $provider, $provider->moduleName(), 'Tests\Support\Analytics');
    }
}
