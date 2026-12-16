<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Analytics;

use App\Application\Analytics\DTOs\UsageFilterDTO;
use App\Infrastructure\Analytics\UsageFilterRegistry;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

final class UsageFilterRegistryTest extends TestCase
{
    private UsageFilterRegistry $registry;

    private Repository $cache;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cache = new Repository(new ArrayStore);
        $cache = $this->cache;
        $this->registry = new UsageFilterRegistry(new DailyWarnings('test:', static fn () => $cache), static fn () => $cache);
    }

    public function test_a_page_reports_the_filters_it_declares(): void
    {
        $this->registry->registerMany([
            UsageFilterDTO::closed('system', 'Tables/Index', ['dnd5e']),
            UsageFilterDTO::open('text', 'Tables/Index'),
            UsageFilterDTO::closed('tag', 'Events/Index', ['a']),
        ], 'game-tables', ['Tables', 'Events']);

        $this->assertSame(['system' => ['dnd5e'], 'text' => null], $this->registry->forPage('Tables/Index'));
        $this->assertSame([], $this->registry->forPage('Unknown/Page'));
    }

    public function test_values_are_read_from_data_only_for_the_page_asked(): void
    {
        $reads = new \ArrayObject([]);
        $this->registry->registerMany([
            UsageFilterDTO::fromData('tag', 'Events/Index', static function () use ($reads): array {
                $reads->append(true);

                return ['a', 'b'];
            }),
        ]);

        $this->assertSame([], $this->registry->forPage('Articles/Index'));
        $this->assertCount(0, $reads);
        $this->assertSame(['tag' => ['a', 'b']], $this->registry->forPage('Events/Index'));
        $this->assertCount(1, $reads);
    }

    public function test_values_from_data_are_cleaned(): void
    {
        $this->registry->registerMany([
            UsageFilterDTO::fromData('tag', 'Events/Index', static fn (): array => ['a', 'A', 'ana@example.org', 'a', 'set', 'none', 3, 'b']),
        ]);

        $this->assertSame(['tag' => ['a', 'b']], $this->registry->forPage('Events/Index'));
    }

    public function test_a_closure_that_fails_drops_its_filter_alone_and_warns_once(): void
    {
        Log::shouldReceive('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => ($context['exception'] ?? null) === RuntimeException::class
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'secret@example.org'),
        );
        $this->registry->registerMany([
            UsageFilterDTO::fromData('tag', 'Events/Index', static fn (): array => throw new RuntimeException('secret@example.org')),
            UsageFilterDTO::closed('year', 'Events/Index', ['2026']),
        ], 'some-module', ['Events']);

        $this->assertSame(['year' => ['2026']], $this->registry->forPage('Events/Index'));
        $this->assertSame(['year' => ['2026']], $this->registry->forPage('Events/Index'));
    }

    public function test_a_closure_that_does_not_return_a_list_drops_its_filter(): void
    {
        Log::spy();
        $this->registry->registerMany([
            UsageFilterDTO::fromData('tag', 'Events/Index', static fn (): array => ['x' => 'a']),
        ]);

        $this->assertSame([], $this->registry->forPage('Events/Index'));
    }

    public function test_a_key_declared_twice_for_a_page_is_left_out_whoever_owns_it(): void
    {
        Log::spy();
        $this->registry->registerMany([UsageFilterDTO::closed('tag', 'Events/Index', ['a'])], 'one', ['Events']);
        $this->registry->registerMany([UsageFilterDTO::closed('tag', 'Events/Index', ['b'])], 'other', ['Events']);

        $this->assertSame([], $this->registry->forPage('Events/Index'));
    }

    public function test_a_module_only_declares_filters_on_its_own_pages(): void
    {
        Log::shouldReceive('warning')->once();
        $this->registry->registerMany([
            UsageFilterDTO::closed('mode', 'Forum/Index', ['a']),
            UsageFilterDTO::closed('mode', 'Events/Index', ['b']),
        ], 'forum', ['Forum']);

        $this->assertSame(['mode' => ['a']], $this->registry->forPage('Forum/Index'));
        $this->assertSame([], $this->registry->forPage('Events/Index'));
    }

    public function test_a_module_without_page_prefixes_declares_nothing(): void
    {
        Log::spy();
        $this->registry->registerMany([UsageFilterDTO::open('mode', 'Forum/Index')], 'forum', []);

        $this->assertSame([], $this->registry->forPage('Forum/Index'));
    }

    public function test_the_core_declaration_stands_over_a_duplicate_of_a_module(): void
    {
        Log::spy();
        $this->registry->registerMany([UsageFilterDTO::closed('tag', 'Events/Index', ['core'])]);
        // A module with an overlapping prefix
        $this->registry->registerMany([UsageFilterDTO::closed('tag', 'Events/Index', ['other'])], 'events-plus', ['Events']);

        $this->assertSame(['tag' => ['core']], $this->registry->forPage('Events/Index'));
    }

    public function test_a_page_keeps_a_limited_number_of_filters(): void
    {
        Log::spy();
        $filters = array_map(static fn (int $n): UsageFilterDTO => UsageFilterDTO::open('f'.$n, 'Events/Index'), range(1, 12));
        $this->registry->registerMany($filters);

        $this->assertCount(UsageFilterRegistry::MAX_PER_PAGE, $this->registry->forPage('Events/Index'));
    }

    public function test_values_from_data_are_kept_for_a_few_minutes(): void
    {
        $reads = new \ArrayObject([]);
        $this->registry->registerMany([
            UsageFilterDTO::fromData('tag', 'Events/Index', static function () use ($reads): array {
                $reads->append(true);

                return ['a'];
            }),
        ]);

        $this->registry->forPage('Events/Index');
        $this->registry->forPage('Events/Index');

        $this->assertCount(1, $reads);
        $this->assertSame(['tag' => ['a']], $this->registry->forPage('Events/Index'));
    }

    public function test_a_failing_cache_never_stops_a_filter(): void
    {
        $registry = new UsageFilterRegistry(
            new DailyWarnings('test:', fn () => $this->cache),
            static fn () => throw new RuntimeException('cache down'),
        );
        $registry->registerMany([UsageFilterDTO::fromData('tag', 'Events/Index', static fn (): array => ['a'])]);

        $this->assertSame(['tag' => ['a']], $registry->forPage('Events/Index'));
    }
}
