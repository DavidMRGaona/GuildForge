<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Analytics;

use App\Http\Middleware\SecurityHeadersMiddleware;
use App\Infrastructure\Analytics\PublicMiddlewareRegistry;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Log;
use Tests\Support\Analytics\UnclassifiedMiddleware;
use Tests\TestCase;

final class PublicMiddlewareRegistryTest extends TestCase
{
    private const string NAMESPACE = 'Tests\Support\Analytics';

    private PublicMiddlewareRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();

        $cache = new Repository(new ArrayStore);
        $this->registry = new PublicMiddlewareRegistry(new DailyWarnings('test:', static fn () => $cache));
    }

    public function test_a_class_of_the_declaring_module_is_kept(): void
    {
        $this->registry->registerMany([UnclassifiedMiddleware::class], 'example-module', self::NAMESPACE);

        $this->assertSame([UnclassifiedMiddleware::class], $this->registry->classes());
    }

    public function test_a_class_of_another_namespace_is_ignored_and_warned(): void
    {
        Log::shouldReceive('warning')->once();

        $this->registry->registerMany([SecurityHeadersMiddleware::class], 'example-module', self::NAMESPACE);
        $this->registry->registerMany([SecurityHeadersMiddleware::class], 'example-module', self::NAMESPACE);

        $this->assertSame([], $this->registry->classes());
    }

    public function test_a_namespace_that_only_starts_alike_is_foreign(): void
    {
        $this->registry->registerMany([UnclassifiedMiddleware::class], 'example-module', 'Tests\Support\Analyt');

        $this->assertSame([], $this->registry->classes());
    }

    public function test_an_unknown_class_or_anything_else_is_ignored_and_warned(): void
    {
        Log::shouldReceive('warning')->atLeast()->once();

        $this->registry->registerMany(['Tests\Support\Analytics\DoesNotExist', 42, null], 'example-module', self::NAMESPACE);

        $this->assertSame([], $this->registry->classes());
    }

    public function test_the_list_is_sorted_and_without_repeats(): void
    {
        $this->registry->registerMany([UnclassifiedMiddleware::class, UnclassifiedMiddleware::class], 'a', self::NAMESPACE);
        $this->registry->registerMany([UnclassifiedMiddleware::class], 'b', self::NAMESPACE);

        $this->assertSame([UnclassifiedMiddleware::class], $this->registry->classes());
    }

    public function test_declarations_that_could_not_be_read_count_as_nothing_and_warn(): void
    {
        Log::shouldReceive('warning')->atLeast()->once();

        $this->registry->unreadable('example-module', \RuntimeException::class);

        $this->assertSame([], $this->registry->classes());
    }
}
