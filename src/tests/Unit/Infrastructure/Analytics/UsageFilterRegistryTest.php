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

    protected function setUp(): void
    {
        parent::setUp();

        $cache = new Repository(new ArrayStore);
        $this->registry = new UsageFilterRegistry(new DailyWarnings('test:', static fn () => $cache));
    }

    public function test_a_page_reports_the_filters_it_declares(): void
    {
        $this->registry->registerMany([
            UsageFilterDTO::closed('system', 'Tables/Index', ['dnd5e']),
            UsageFilterDTO::open('text', 'Tables/Index'),
            UsageFilterDTO::closed('tag', 'Events/Index', ['a']),
        ], 'game-tables');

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
        ], 'some-module');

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
        $this->registry->registerMany([UsageFilterDTO::closed('tag', 'Events/Index', ['a'])]);
        $this->registry->registerMany([UsageFilterDTO::closed('tag', 'Events/Index', ['b'])], 'other');

        $this->assertSame([], $this->registry->forPage('Events/Index'));
    }
}
