<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics\Usage;

use App\Application\Analytics\DTOs\UsageEventDefinitionDTO;
use App\Application\Analytics\DTOs\UsagePropertyDTO;
use App\Application\Analytics\Services\UsageEventCatalogInterface;
use App\Domain\Analytics\Enums\UsageEventSource;
use App\Domain\Analytics\Enums\UsageOrigin;
use App\Infrastructure\Analytics\Usage\UsageEventCatalog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * The catalogue of usage events (core#943): only what is declared, by its owner, once.
 */
final class UsageEventCatalogTest extends TestCase
{
    private UsageEventCatalog $catalog;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->catalog = new UsageEventCatalog;
    }

    public function test_it_is_a_singleton_with_the_core_browser_events(): void
    {
        $catalog = app(UsageEventCatalogInterface::class);

        $this->assertSame($catalog, app(UsageEventCatalogInterface::class));
        $this->assertNotNull($catalog->find('core.page.viewed'));
        $this->assertNotNull($catalog->find('core.filter.applied'));
        $this->assertNotNull($catalog->find('core.search.performed'));
    }

    public function test_the_core_browser_events_match_what_filters_and_search_send(): void
    {
        $browser = app(UsageEventCatalogInterface::class)->forBrowser();

        $this->assertSame(['filter' => ['type' => 'key'], 'value' => ['type' => 'key']], $browser['core.filter.applied']);
        $this->assertSame([
            'scope' => ['type' => 'key'],
            'results_bucket' => ['type' => 'bucket'],
            'length_bucket' => ['type' => 'choice', 'choices' => ['1-2', '3-5', '6-10', '11-20', '21+']],
            'term' => ['type' => 'text', 'maxLength' => 50],
        ], $browser['core.search.performed']);
    }

    public function test_a_module_declares_its_own_events(): void
    {
        $this->catalog->registerMany([
            new UsageEventDefinitionDTO('forum.thread.created', 'Hilo creado', [
                'kind' => UsagePropertyDTO::choice(['free', 'context']),
            ]),
        ], 'forum');

        $definition = $this->catalog->find('forum.thread.created');

        $this->assertNotNull($definition);
        $this->assertSame(['free', 'context'], $definition->properties['kind']->choices);
        $this->assertArrayHasKey('forum.thread.created', $this->catalog->all());
    }

    public function test_an_event_of_another_owner_is_left_out_with_a_warning(): void
    {
        $log = Log::spy();

        $this->catalog->registerMany([
            new UsageEventDefinitionDTO('surveys.answer.sent', 'Ajeno', []),
            new UsageEventDefinitionDTO('core.thing.done', 'Del core', []),
            new UsageEventDefinitionDTO('panel.event.created', 'Del panel', []),
        ], 'forum');

        $this->assertNull($this->catalog->find('surveys.answer.sent'));
        $this->assertNull($this->catalog->find('core.thing.done'));
        $this->assertSame([], $this->catalog->all());

        $log->shouldHaveReceived('warning')->withArgs(
            static fn (string $message, array $context): bool => ($context['reason'] ?? null) === 'foreign'
                && ($context['module'] ?? null) === 'forum'
                && ! in_array('Ajeno', $context, true),
        )->atLeast()->once();
    }

    public function test_invalid_definitions_are_left_out(): void
    {
        $this->catalog->registerMany([
            new UsageEventDefinitionDTO('forum.Thread.created', 'Mayúsculas', []),
            new UsageEventDefinitionDTO('forum.thread', 'Dos partes', []),
            new UsageEventDefinitionDTO('forum.thread.'.str_repeat('a', 40), 'Largo', []),
            new UsageEventDefinitionDTO('forum.post.created', 'Clave reservada', ['module' => UsagePropertyDTO::boolean()]),
            new UsageEventDefinitionDTO('forum.post.edited', 'Clave mala', ['Bad Key' => UsagePropertyDTO::boolean()]),
            new UsageEventDefinitionDTO('forum.post.searched', 'Texto de módulo', ['term' => UsagePropertyDTO::text()]),
            new UsageEventDefinitionDTO('forum.post.moved', 'Valores malos', ['to' => UsagePropertyDTO::choice(['Sala uno'])]),
            new UsageEventDefinitionDTO('forum.post.liked', 'Sin valores', ['to' => UsagePropertyDTO::choice([])]),
            new UsageEventDefinitionDTO('forum.post.read', '', []),
        ], 'forum');

        $this->assertSame([], $this->catalog->all());
    }

    public function test_a_name_declared_twice_is_left_out_both_times(): void
    {
        $this->catalog->registerMany([new UsageEventDefinitionDTO('forum.thread.created', 'Uno', [])], 'forum');
        $this->catalog->registerMany([new UsageEventDefinitionDTO('forum.thread.created', 'Dos', [])], 'forum');
        $this->catalog->registerMany([new UsageEventDefinitionDTO('forum.thread.closed', 'Tres', [])], 'forum');

        $this->assertNull($this->catalog->find('forum.thread.created'));
        $this->assertNotNull($this->catalog->find('forum.thread.closed'));
    }

    public function test_the_core_may_declare_texts_and_keys(): void
    {
        $this->catalog->registerMany([
            new UsageEventDefinitionDTO('core.search.tried', 'Búsqueda', ['term' => UsagePropertyDTO::text(20)], UsageEventSource::Browser),
        ]);

        $this->assertNotNull($this->catalog->find('core.search.tried'));
    }

    public function test_the_panel_events_are_declared_by_the_core(): void
    {
        foreach (['created', 'updated', 'deleted', 'restored', 'action'] as $verb) {
            $definition = $this->catalog->find('panel.knowledge-guide.'.$verb);

            $this->assertNotNull($definition, $verb);
            $this->assertSame(UsageEventSource::Server, $definition->source);
            $this->assertSame(['resource', 'action'], array_keys($definition->properties));
        }

        $this->assertNull($this->catalog->find('panel.event.opened'));
    }

    public function test_clean_keeps_only_declared_properties_that_fit(): void
    {
        $definition = new UsageEventDefinitionDTO('core.thing.done', 'Prueba', [
            'kind' => UsagePropertyDTO::choice(UsageOrigin::class),
            'count' => UsagePropertyDTO::bucket(),
            'first' => UsagePropertyDTO::boolean(),
            'term' => UsagePropertyDTO::text(10),
            'resource' => UsagePropertyDTO::key(),
        ]);

        $this->assertSame([
            'kind' => 'staff',
            'count' => '6-20',
            'first' => true,
            'term' => 'hola mundo',
            'resource' => 'knowledge-guide',
        ], $this->catalog->clean($definition, [
            'kind' => UsageOrigin::Staff,
            'count' => 7,
            'first' => true,
            'term' => "  hola\u{202E}  mundo de los juegos ",
            'resource' => 'knowledge-guide',
            'email' => 'ana@example.org',
        ]));

        $this->assertSame([], $this->catalog->clean($definition, [
            'kind' => 'nobody',
            'count' => -1,
            'first' => 'yes',
            'term' => ['nested'],
            'resource' => 'Knowledge Guide',
        ]));

        $this->assertSame([], $this->catalog->clean($definition, ['term' => 'ana@example.org']));
        $this->assertSame(['resource' => 'category:rol'], $this->catalog->clean($definition, ['resource' => 'category:rol']));
        $this->assertSame(['count' => '21+'], $this->catalog->clean($definition, ['count' => '21+']));
        $this->assertSame(['count' => '0'], $this->catalog->clean($definition, ['count' => 0]));
        $this->assertSame([], $this->catalog->clean($definition, ['count' => 2.5]));
    }

    public function test_the_browser_gets_its_events_only(): void
    {
        $this->catalog->registerMany([
            new UsageEventDefinitionDTO('forum.thread.created', 'Servidor', []),
            new UsageEventDefinitionDTO('forum.reply.clicked', 'Navegador', ['where' => UsagePropertyDTO::choice(['top', 'bottom'])], UsageEventSource::Browser),
            new UsageEventDefinitionDTO('forum.post.shared', 'Ambos', ['first' => UsagePropertyDTO::boolean()], UsageEventSource::Both),
        ], 'forum');

        $browser = $this->catalog->forBrowser();

        $this->assertArrayNotHasKey('forum.thread.created', $browser);
        $this->assertSame(['where' => ['type' => 'choice', 'choices' => ['top', 'bottom']]], $browser['forum.reply.clicked']);
        $this->assertSame(['first' => ['type' => 'boolean']], $browser['forum.post.shared']);
    }
}
