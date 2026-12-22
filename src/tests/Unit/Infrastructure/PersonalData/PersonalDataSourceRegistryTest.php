<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\PersonalData;

use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Infrastructure\PersonalData\PersonalDataSourceRegistry;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use stdClass;
use Tests\Support\PersonalData\FakePersonalDataSource;
use Tests\TestCase;

final class PersonalDataSourceRegistryTest extends TestCase
{
    private PersonalDataSourceRegistry $registry;

    private int $bindings = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = new PersonalDataSourceRegistry($this->app, new Repository(new ArrayStore));
    }

    public function test_the_registry_is_a_singleton_with_the_core_sources(): void
    {
        $registry = $this->app->make(PersonalDataSourceRegistryInterface::class);

        $this->assertSame($registry, $this->app->make(PersonalDataSourceRegistryInterface::class));
        $this->assertNotNull($registry->find('core.account'));
        $this->assertSame([], $registry->unavailable());
    }

    public function test_a_module_source_is_found_by_key_with_its_module(): void
    {
        $class = $this->source('game-tables.participants');
        $this->registry->register($class, 'game-tables');

        $registration = $this->registry->find('game-tables.participants');
        $this->assertNotNull($registration);
        $this->assertSame('game-tables', $registration->module);
        $this->assertSame($class, $registration->class);
        $this->assertNull($this->registry->find('game-tables.other'));
        $this->assertSame([], $this->registry->unavailable());
    }

    public function test_sources_are_sorted_by_key(): void
    {
        $this->registry->register($this->source('forum.posts'), 'forum');
        $this->registry->register($this->source('core.account'));
        $this->registry->register($this->source('forum.drafts'), 'forum');

        $this->assertSame(['core.account', 'forum.drafts', 'forum.posts'], array_map(
            static fn ($registration): string => $registration->key,
            $this->registry->all(),
        ));
    }

    public function test_the_registry_keeps_classes_never_instances(): void
    {
        $built = 0;
        $this->app->bind('counted-personal-data-source', static function () use (&$built): FakePersonalDataSource {
            $built++;

            return new FakePersonalDataSource('forum.posts');
        });
        $this->registry->register('counted-personal-data-source', 'forum');

        $this->registry->all();
        $this->registry->find('forum.posts');

        $this->assertSame(1, $built, 'Built once to read its key, never kept.');
    }

    public function test_a_class_that_is_not_a_source_is_left_out_and_listed(): void
    {
        $log = Log::spy();
        $this->app->bind('not-a-source', static fn (): stdClass => new stdClass);
        $this->registry->register('not-a-source', 'forum');

        $this->assertSame([], $this->registry->all());
        $this->assertSame(['not-a-source'], $this->registry->unavailable());
        $log->shouldHaveReceived('warning')->once();
    }

    public function test_an_invalid_or_foreign_key_is_left_out(): void
    {
        $this->registry->register($this->source('Forum Posts'), 'forum');
        $this->registry->register($forged = $this->source('core.account'), 'forum');
        $this->registry->register($core = $this->source('core.posts'), 'core');

        $this->assertSame([], $this->registry->all());
        $this->assertCount(3, $this->registry->unavailable());
        $this->assertContains($forged, $this->registry->unavailable());
        $this->assertContains($core, $this->registry->unavailable());
    }

    public function test_two_sources_with_one_key_are_both_left_out(): void
    {
        $this->registry->register($this->source('forum.posts'), 'forum');
        $this->registry->register($this->source('forum.posts'), 'forum');

        $this->assertNull($this->registry->find('forum.posts'));
        $this->assertSame(['forum.posts'], $this->registry->unavailable());
    }

    public function test_a_class_that_throws_is_tried_again_on_the_next_lookup(): void
    {
        $state = new \ArrayObject(['fail' => true]);
        $this->app->bind('flaky-personal-data-source', static function () use ($state): FakePersonalDataSource {
            if ($state['fail']) {
                throw new RuntimeException('secret@example.org is unreachable');
            }

            return new FakePersonalDataSource('forum.posts');
        });
        $log = Log::spy();
        $this->registry->register('flaky-personal-data-source', 'forum');

        $this->assertNull($this->registry->find('forum.posts'));
        $this->assertSame(['flaky-personal-data-source'], $this->registry->unavailable());

        $state['fail'] = false;
        $this->assertNotNull($this->registry->find('forum.posts'));
        $this->assertSame([], $this->registry->unavailable());
        $log->shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => ! str_contains((string) json_encode($context), 'secret@'))->once();
    }

    public function test_unregistering_a_module_drops_its_sources(): void
    {
        $this->registry->register($this->source('forum.posts'), 'forum');
        $this->registry->register($this->source('core.account'));

        $this->registry->unregisterModule('forum');

        $this->assertNull($this->registry->find('forum.posts'));
        $this->assertNotNull($this->registry->find('core.account'));
    }

    public function test_a_second_owner_of_one_class_is_refused_and_named(): void
    {
        $class = $this->source('forum.posts');
        $this->registry->register($class, 'forum');
        $this->registry->register($class, 'game-tables');

        $this->assertSame('forum', $this->registry->find('forum.posts')?->module);
        // Its data would be in no answer: a broken source, not a module without one
        $this->assertSame(['game-tables'], $this->registry->unavailable());
    }

    private function source(string $key): string
    {
        $id = 'personal-data-source-'.++$this->bindings;
        $this->app->bind($id, static fn (): FakePersonalDataSource => new FakePersonalDataSource($key));

        return $id;
    }
}
