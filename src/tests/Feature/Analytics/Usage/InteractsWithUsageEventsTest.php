<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics\Usage;

use App\Application\Analytics\DTOs\UsageEventDefinitionDTO;
use App\Application\Analytics\DTOs\UsagePropertyDTO;
use App\Application\Analytics\Services\UsageEventCatalogInterface;
use App\Application\Analytics\Services\UsagePublisherInterface;
use App\Modules\ModuleServiceProvider;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\AssertionFailedError;
use RuntimeException;
use Tests\Support\Analytics\InteractsWithUsageEvents;
use Tests\TestCase;

/**
 * The helper module suites use for their usage events (core#943).
 */
final class InteractsWithUsageEventsTest extends TestCase
{
    use InteractsWithUsageEvents;
    use LazilyRefreshDatabase;

    public function test_valid_declarations_pass(): void
    {
        $this->assertUsageEventsAreValid($this->provider([
            new UsageEventDefinitionDTO('example.thing.done', 'Cosa hecha', ['kind' => UsagePropertyDTO::choice(['a', 'b'])]),
        ]));
    }

    public function test_an_invalid_declaration_fails_with_its_reason(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Usage event [other.thing.done] of [example] would be left out: foreign.');

        $this->assertUsageEventsAreValid($this->provider([
            new UsageEventDefinitionDTO('other.thing.done', 'Ajena'),
        ]));
    }

    public function test_a_name_declared_twice_fails(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('declared twice');

        $this->assertUsageEventsAreValid($this->provider([
            new UsageEventDefinitionDTO('example.thing.done', 'Uno'),
            new UsageEventDefinitionDTO('example.thing.done', 'Dos'),
        ]));
    }

    public function test_the_fake_keeps_what_would_leave(): void
    {
        app(UsageEventCatalogInterface::class)->registerMany([
            new UsageEventDefinitionDTO('example.thing.done', 'Cosa hecha', ['kind' => UsagePropertyDTO::choice(['a', 'b'])]),
        ], 'example');
        $usage = $this->fakeUsageEvents();
        $publisher = app(UsagePublisherInterface::class);

        $publisher->record('example.thing.done', ['kind' => 'a', 'email' => 'ana@example.org']);
        $publisher->record('example.thing.unknown');
        try {
            DB::transaction(static function () use ($publisher): void {
                $publisher->record('example.thing.done', ['kind' => 'b']);

                throw new RuntimeException('rolled back');
            });
        } catch (RuntimeException) {
            // expected
        }

        $usage->assertRecorded('example.thing.done', ['kind' => 'a']);
        // The rolled back one never counts
        $usage->assertRecorded('example.thing.done', null, 1);
        $usage->assertNotRecorded('example.thing.unknown');

        $this->expectException(AssertionFailedError::class);
        $usage->assertNothingUndeclared();
    }

    /**
     * @param  list<UsageEventDefinitionDTO>  $definitions
     */
    private function provider(array $definitions): ModuleServiceProvider
    {
        return new class($this->app, $definitions) extends ModuleServiceProvider
        {
            /**
             * @param  list<UsageEventDefinitionDTO>  $definitions
             */
            public function __construct($app, private readonly array $definitions)
            {
                parent::__construct($app);
            }

            public function moduleName(): string
            {
                return 'example';
            }

            public function registerUsageEvents(): array
            {
                return $this->definitions;
            }
        };
    }
}
