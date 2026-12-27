<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Search;

use App\Application\Knowledge\Services\GuideVisibilityServiceInterface;
use App\Application\Search\DTOs\SiteSearchHitDTO;
use App\Application\Search\DTOs\SiteSearchQueryDTO;
use App\Application\Search\DTOs\SiteSearchResultDTO;
use App\Application\Search\Services\SearchSourceRegistryInterface;
use App\Application\Services\EmailVerificationPolicyInterface;
use App\Domain\Knowledge\Entities\Guide;
use App\Domain\Knowledge\Entities\KnowledgeCategory;
use App\Domain\Knowledge\Enums\GuideAudience;
use App\Domain\Knowledge\ValueObjects\GuideId;
use App\Domain\Search\Enums\SearchAudience;
use App\Infrastructure\Knowledge\Search\MeilisearchHitMapper;
use App\Infrastructure\Search\Persistence\Eloquent\Models\SearchDocumentModel;
use App\Infrastructure\Search\Search\MeilisearchFilter;
use App\Infrastructure\Search\Search\MeilisearchSiteSearch;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Meilisearch\Client;
use Meilisearch\Contracts\MultiSearchFederation;
use Meilisearch\Contracts\SearchQuery;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;
use Tests\Support\Knowledge\KnowledgeGuides;
use Tests\Support\Logging\RecordingLogger;
use Tests\Support\Search\CheckingSearchSource;
use Tests\Support\Search\SnippetWithholdingSearchSource;
use Tests\TestCase;
use UnexpectedValueException;

final class MeilisearchSiteSearchTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const array TYPES = ['events', 'articles', 'galleries'];

    private const string DOCUMENTS = 'site_search_documents';

    private const string GUIDES = 'site_knowledge_guides';

    private const string PRE = MeilisearchHitMapper::HIGHLIGHT_PRE_TAG;

    private const string POST = MeilisearchHitMapper::HIGHLIGHT_POST_TAG;

    /** @var list<array{queries: list<array<string, mixed>>, federation: array<string, mixed>|null}> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['scout.prefix' => 'site_']);
        $this->travelTo(now()->setDate(2026, 11, 15)->setTime(12, 0));
        $this->visibleGuides([
            KnowledgeGuides::make('core.signup', title: 'Apuntarse a una partida'),
            KnowledgeGuides::make('core.password', title: 'Cambiar la contraseña'),
        ]);
        // No source of these types checks its results unless a test registers one
        $this->app->make(SearchSourceRegistryInterface::class)->clear();
    }

    public function test_builds_four_weighted_queries(): void
    {
        $this->engineAnswers(['hits' => [], 'facetsByIndex' => []]);
        $now = now()->getTimestamp();

        $this->search('dragones', offset: 20, limit: 20);

        $this->assertCount(1, $this->calls);
        $call = $this->calls[0];
        $this->assertSame(['limit' => 20, 'offset' => 20, 'facetsByIndex' => [self::DOCUMENTS => ['type'], self::GUIDES => ['locale']]], $call['federation']);

        $queries = $call['queries'];
        $this->assertSame([self::DOCUMENTS, self::DOCUMENTS, self::DOCUMENTS, self::GUIDES], array_column($queries, 'indexUid'));
        $this->assertSame(['dragones', 'dragones', 'dragones', 'dragones'], array_column($queries, 'q'));
        // To come, without a date, past and the help: what is to come only wins an equal match
        $this->assertSame([['weight' => 1.0], ['weight' => 0.99], ['weight' => 0.5], ['weight' => 0.99]], array_column($queries, 'federationOptions'));

        $documents = 'type IN ["events", "articles", "galleries"] AND audience IN ["public", "authenticated"]';
        $this->assertSame(["{$documents} AND finished = false AND ends_at_ts >= {$now}"], $queries[0]['filter']);
        $this->assertSame(["{$documents} AND finished = false AND ends_at_ts IS NULL"], $queries[1]['filter']);
        $this->assertSame(["{$documents} AND (finished = true OR ends_at_ts < {$now})"], $queries[2]['filter']);
        $this->assertSame(['active = true AND locale = "es" AND audience = "site" AND guide_id IN ["core.signup", "core.password"]'], $queries[3]['filter']);

        foreach ($queries as $query) {
            $this->assertArrayNotHasKey('limit', $query);
            $this->assertArrayNotHasKey('offset', $query);
            $this->assertSame(self::PRE, $query['highlightPreTag']);
            $this->assertSame(self::POST, $query['highlightPostTag']);
        }
        $this->assertSame(['id'], $queries[0]['attributesToRetrieve']);
        $this->assertSame(['guide_id', 'locale'], $queries[3]['attributesToRetrieve']);
    }

    public function test_help_is_left_out_without_a_user_or_without_visible_guides(): void
    {
        $this->engineAnswers(['hits' => [], 'facetsByIndex' => []]);

        $this->search('dragones', user: null);
        $this->search('dragones', includeHelp: false);
        $this->visibleGuides([]);
        $this->search('dragones');

        $this->assertCount(3, $this->calls);
        foreach ($this->calls as $call) {
            $this->assertSame([self::DOCUMENTS, self::DOCUMENTS, self::DOCUMENTS], array_column($call['queries'], 'indexUid'));
            $this->assertSame([self::DOCUMENTS => ['type']], $call['federation']['facetsByIndex'] ?? null);
        }
    }

    public function test_help_is_left_out_when_the_user_may_not_have_it(): void
    {
        $policy = Mockery::mock(EmailVerificationPolicyInterface::class);
        $policy->shouldReceive('mustVerify')->andReturnTrue();
        $this->app->instance(EmailVerificationPolicyInterface::class, $policy);
        $this->engineAnswers(['hits' => [], 'facetsByIndex' => []]);

        // Asked for help, but the engine checks again who may have it
        $this->search('dragones');

        $this->assertCount(1, $this->calls);
        $this->assertSame([self::DOCUMENTS, self::DOCUMENTS, self::DOCUMENTS], array_column($this->calls[0]['queries'], 'indexUid'));
    }

    public function test_quotes_hostile_values_in_filters(): void
    {
        $hostile = 'evil" OR audience = "members\\';
        $this->assertSame('"evil\\" OR audience = \\"members\\\\"', MeilisearchFilter::quote($hostile));
        $this->assertSame('type IN ["a\\"b"]', MeilisearchFilter::in('type', ['a"b']));

        $this->engineAnswers(['hits' => [], 'facetsByIndex' => []]);

        $this->search('dragones', types: ['events', $hostile], user: null);

        $filter = $this->calls[0]['queries'][0]['filter'][0] ?? '';
        $this->assertIsString($filter);
        $this->assertStringStartsWith('type IN ["events", "evil\\" OR audience = \\"members\\\\"] AND audience IN ["public", "authenticated"] AND ', $filter);
    }

    public function test_tab_sends_only_its_query(): void
    {
        $this->engineAnswers(
            federated: ['hits' => []],
            counts: ['results' => [
                ['indexUid' => self::DOCUMENTS, 'hits' => [], 'facetDistribution' => ['type' => ['events' => 4]]],
                ['indexUid' => self::GUIDES, 'hits' => [], 'facetDistribution' => ['locale' => ['es' => 1]]],
            ]],
        );

        $this->search('dragones', type: 'help', offset: 0, limit: 20);
        $this->search('dragones', type: 'events', offset: 0, limit: 20);

        $federated = array_values(array_filter($this->calls, static fn (array $call): bool => $call['federation'] !== null));
        $this->assertCount(2, $federated);

        $this->assertSame([self::GUIDES], array_column($federated[0]['queries'], 'indexUid'));
        $this->assertSame(['limit' => 20, 'offset' => 0], $federated[0]['federation']);

        $this->assertSame([self::DOCUMENTS, self::DOCUMENTS, self::DOCUMENTS], array_column($federated[1]['queries'], 'indexUid'));
        foreach ($federated[1]['queries'] as $query) {
            $filter = $query['filter'][0] ?? '';
            $this->assertIsString($filter);
            $this->assertStringStartsWith('type IN ["events"] AND ', $filter);
        }

        // The counts of every tab still come along, in one request without federation
        $counts = array_values(array_filter($this->calls, static fn (array $call): bool => $call['federation'] === null));
        $this->assertCount(2, $counts);
        $this->assertSame([self::DOCUMENTS, self::GUIDES], array_column($counts[0]['queries'], 'indexUid'));
        $this->assertSame([0, 0], array_column($counts[0]['queries'], 'limit'));
        $this->assertSame([['type'], ['locale']], array_column($counts[0]['queries'], 'facets'));
        $this->assertSame(['type IN ["events", "articles", "galleries"] AND audience IN ["public", "authenticated"]'], $counts[0]['queries'][0]['filter']);
    }

    public function test_maps_hits_in_engine_order_and_drops_unknown_ids(): void
    {
        $upcoming = $this->document([
            'title' => 'Partida de dragones',
            'url' => '/eventos/partida',
            'meta' => 'Sala 1',
            'image_public_id' => 'events/dragones.jpg',
            'starts_at' => now()->addDays(2),
            'published_at' => now()->subDay(),
        ]);
        $past = $this->document(['title' => 'Liga de dragones', 'starts_at' => now()->subDays(3), 'ends_at' => now()->subDays(2)]);
        $members = $this->document(['title' => 'Solo socios', 'audience' => SearchAudience::Members->value]);

        $this->engineAnswers([
            'hits' => [
                $this->documentHit($past, ['body' => 'Una liga de '.self::PRE.'dragones'.self::POST, 'meta' => null]),
                $this->guideHit('core.signup', ['body_text' => 'Cómo '.self::PRE.'apuntarse'.self::POST.' a una mesa', 'summary' => 'Resumen']),
                $this->documentHit((string) Str::uuid(), []),
                $this->documentHit('not-a-uuid', []),
                $this->documentHit($members, []),
                $this->guideHit('core.hidden', []),
                $this->documentHit($upcoming, ['body' => 'Sin coincidencia', 'meta' => 'Sala de '.self::PRE.'dragones'.self::POST]),
            ],
            'facetsByIndex' => [
                self::DOCUMENTS => ['distribution' => ['type' => ['events' => 3]]],
                self::GUIDES => ['distribution' => ['locale' => ['es' => 1]]],
            ],
        ]);

        $result = $this->search('dragones');

        $this->assertSame(
            ['Liga de dragones', 'Apuntarse a una partida', 'Partida de dragones'],
            array_map(static fn (SiteSearchHitDTO $hit): string => $hit->title, $result->hits),
        );

        [$pastHit, $help, $upcomingHit] = $result->hits;
        $this->assertSame('events', $pastHit->type);
        $this->assertTrue($pastHit->past);
        $this->assertSame([['text' => 'Una liga de ', 'match' => false], ['text' => 'dragones', 'match' => true]], $pastHit->snippet);

        $this->assertSame('help', $help->type);
        $this->assertSame('/ayuda/core.signup', $help->url);
        $this->assertSame('Primeros pasos', $help->meta);
        $this->assertFalse($help->past);
        $this->assertNull($help->imagePublicId);
        $this->assertNull($help->startsAt);
        $this->assertSame([
            ['text' => 'Cómo ', 'match' => false],
            ['text' => 'apuntarse', 'match' => true],
            ['text' => ' a una mesa', 'match' => false],
        ], $help->snippet);

        $this->assertFalse($upcomingHit->past);
        $this->assertSame('/eventos/partida', $upcomingHit->url);
        $this->assertSame('Sala 1', $upcomingHit->meta);
        $this->assertSame('events/dragones.jpg', $upcomingHit->imagePublicId);
        $this->assertSame(now()->addDays(2)->getTimestamp(), $upcomingHit->startsAt?->getTimestamp());
        $this->assertSame(now()->subDay()->getTimestamp(), $upcomingHit->publishedAt?->getTimestamp());
        $this->assertNull($help->publishedAt);
        $this->assertSame([['text' => 'Sala de ', 'match' => false], ['text' => 'dragones', 'match' => true]], $upcomingHit->snippet);
    }

    public function test_rows_the_source_no_longer_shows_are_left_out_of_hits_and_counts(): void
    {
        $event = $this->document(['title' => 'Dragones del evento']);
        $visible = $this->document(['type' => 'articles', 'source_id' => 'a-visible', 'title' => 'Dragones visibles']);
        $hidden = $this->document(['type' => 'articles', 'source_id' => 'a-hidden', 'title' => 'Dragones ocultos']);
        $source = $this->checking(CheckingSearchSource::allowing('articles', ['a-visible']));
        $user = new stdClass;
        $this->engineAnswers(
            federated: [
                'hits' => [$this->documentHit($hidden, []), $this->documentHit($event, []), $this->documentHit($visible, [])],
                'facetsByIndex' => [self::DOCUMENTS => ['distribution' => ['type' => ['events' => 1, 'articles' => 5]]]],
            ],
            counts: ['results' => [
                ['indexUid' => self::DOCUMENTS, 'hits' => [], 'facetDistribution' => ['type' => ['events' => 1, 'articles' => 5]]],
            ]],
        );

        $all = $this->search('dragones', user: $user, includeHelp: false);

        $this->assertSame(['Dragones del evento', 'Dragones visibles'], array_map(static fn (SiteSearchHitDTO $hit): string => $hit->title, $all->hits));
        $this->assertSame(['events' => 1, 'articles' => 4], $all->counts);
        $this->assertSame(5, $all->total);
        $this->assertCount(1, $source->checks);
        $this->assertEqualsCanonicalizing(['a-hidden', 'a-visible'], $source->checks[0]['ids']);
        $this->assertSame($user, $source->checks[0]['user']);

        $tab = $this->search('dragones', type: 'articles', user: $user, includeHelp: false);
        $this->assertSame(['events' => 1, 'articles' => 4], $tab->counts);
        $this->assertSame(4, $tab->total);
    }

    public function test_a_check_that_fails_leaves_out_its_type_and_logs_an_error(): void
    {
        $logger = new RecordingLogger;
        $this->app->instance(LoggerInterface::class, $logger);
        $event = $this->document(['title' => 'Dragones del evento']);
        $article = $this->document(['type' => 'articles', 'source_id' => 'a1', 'title' => 'Dragones uno']);
        $this->checking(new CheckingSearchSource('articles', static fn (): never => throw new RuntimeException('Gone')));
        $this->engineAnswers([
            'hits' => [$this->documentHit($article, []), $this->documentHit($event, [])],
            'facetsByIndex' => [self::DOCUMENTS => ['distribution' => ['type' => ['events' => 1, 'articles' => 1]]]],
        ]);

        $result = $this->search('dragones', includeHelp: false);

        $this->assertSame(['Dragones del evento'], array_map(static fn (SiteSearchHitDTO $hit): string => $hit->title, $result->hits));
        $this->assertSame(['events' => 1], $result->counts);
        $this->assertSame(1, $result->total);
        $this->assertSame(['error'], array_column($logger->records, 'level'));
    }

    public function test_a_row_whose_stored_text_is_stale_shows_its_title_without_the_snippet(): void
    {
        $stale = $this->document(['type' => 'articles', 'source_id' => 'a-stale', 'title' => 'Tema de dragones']);
        $fresh = $this->document(['type' => 'articles', 'source_id' => 'a-fresh', 'title' => 'Otro tema']);
        $source = $this->withholding(SnippetWithholdingSearchSource::withholding('articles', ['a-stale']));
        $user = new stdClass;
        $this->engineAnswers([
            'hits' => [
                $this->documentHit($stale, ['body' => 'Texto oculto sobre '.self::PRE.'dragones'.self::POST, 'meta' => null]),
                $this->documentHit($fresh, ['body' => 'Texto que vale sobre '.self::PRE.'dragones'.self::POST, 'meta' => null]),
            ],
            'facetsByIndex' => [self::DOCUMENTS => ['distribution' => ['type' => ['articles' => 2]]]],
        ]);

        $result = $this->search('dragones', user: $user, includeHelp: false);

        $this->assertSame(['Tema de dragones', 'Otro tema'], array_map(static fn (SiteSearchHitDTO $hit): string => $hit->title, $result->hits));
        $this->assertSame([], $result->hits[0]->snippet);
        $this->assertContains(['text' => 'dragones', 'match' => true], $result->hits[1]->snippet);
        $this->assertSame(['articles' => 2], $result->counts);
        $this->assertSame(2, $result->total);
        $this->assertCount(1, $source->calls);
        $this->assertEqualsCanonicalizing(['a-stale', 'a-fresh'], $source->calls[0]['ids']);
        $this->assertSame($user, $source->calls[0]['user']);
    }

    public function test_a_failing_snippet_check_shows_its_type_without_snippets_and_logs_an_error(): void
    {
        $logger = new RecordingLogger;
        $this->app->instance(LoggerInterface::class, $logger);
        $event = $this->document(['title' => 'Dragones del evento']);
        $article = $this->document(['type' => 'articles', 'source_id' => 'a1', 'title' => 'Dragones uno']);
        $this->withholding(new SnippetWithholdingSearchSource('articles', static fn (): never => throw new RuntimeException('Gone')));
        $this->engineAnswers([
            'hits' => [
                $this->documentHit($article, ['body' => 'Más '.self::PRE.'dragones'.self::POST]),
                $this->documentHit($event, ['body' => 'Una tarde con '.self::PRE.'dragones'.self::POST]),
            ],
            'facetsByIndex' => [self::DOCUMENTS => ['distribution' => ['type' => ['events' => 1, 'articles' => 1]]]],
        ]);

        $result = $this->search('dragones', includeHelp: false);

        $this->assertSame(['Dragones uno', 'Dragones del evento'], array_map(static fn (SiteSearchHitDTO $hit): string => $hit->title, $result->hits));
        $this->assertSame([], $result->hits[0]->snippet);
        $this->assertNotSame([], $result->hits[1]->snippet);
        $this->assertSame(2, $result->total);
        $this->assertSame(['error'], array_column($logger->records, 'level'));
    }

    public function test_counts_come_from_type_facet_plus_help_hits(): void
    {
        $this->engineAnswers(
            federated: [
                'hits' => [],
                'facetsByIndex' => [
                    self::DOCUMENTS => ['distribution' => ['type' => ['galleries' => 2, 'events' => 3, 'articles' => 0, 'unknown' => 9]]],
                    self::GUIDES => ['distribution' => ['locale' => ['es' => 2]]],
                ],
            ],
            counts: ['results' => [
                ['indexUid' => self::DOCUMENTS, 'hits' => [], 'facetDistribution' => ['type' => ['galleries' => 2, 'events' => 3]]],
                ['indexUid' => self::GUIDES, 'hits' => [], 'facetDistribution' => ['locale' => ['es' => 2]]],
            ]],
        );

        $all = $this->search('dragones');
        $this->assertSame(['events' => 3, 'galleries' => 2, 'help' => 2], $all->counts);
        $this->assertSame(7, $all->total);

        $tab = $this->search('dragones', type: 'galleries');
        $this->assertSame(['events' => 3, 'galleries' => 2, 'help' => 2], $tab->counts);
        $this->assertSame(2, $tab->total);

        // A tab without matches answers from the counts alone
        $before = count($this->calls);
        $empty = $this->search('dragones', type: 'articles');
        $this->assertSame(0, $empty->total);
        $this->assertSame([], $empty->hits);
        $this->assertSame([null], array_column(array_slice($this->calls, $before), 'federation'));
    }

    public function test_blank_query_asks_nothing(): void
    {
        $this->engineAnswers(['hits' => []]);

        $result = $this->search('   ');

        $this->assertEquals(SiteSearchResultDTO::empty(), $result);
        $this->assertSame([], $this->calls);
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    #[DataProvider('malformedAnswers')]
    public function test_an_answer_without_hits_or_facets_throws_so_the_fallback_answers(array $answer): void
    {
        $this->engineAnswers($answer);

        $this->expectException(UnexpectedValueException::class);

        $this->search('dragones');
    }

    public function test_a_tab_request_needs_hits_but_not_facets(): void
    {
        $this->engineAnswers(['hits' => []], ['results' => [['indexUid' => self::GUIDES, 'facetDistribution' => ['locale' => ['es' => 1]]]]]);

        $this->assertSame([], $this->search('dragones', type: 'help')->hits);

        $this->engineAnswers(['facetsByIndex' => []], ['results' => [['indexUid' => self::GUIDES, 'facetDistribution' => ['locale' => ['es' => 1]]]]]);

        $this->expectException(UnexpectedValueException::class);

        $this->search('dragones', type: 'help');
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function malformedAnswers(): array
    {
        return [
            'missing hits' => [['facetsByIndex' => []]],
            'hits that are not a list' => [['hits' => 'none', 'facetsByIndex' => []]],
            'missing facets' => [['hits' => []]],
            'facets that are not a map' => [['hits' => [], 'facetsByIndex' => 'none']],
        ];
    }

    /**
     * @param  list<string>  $types
     */
    private function search(
        string $query,
        array $types = self::TYPES,
        ?string $type = null,
        int $offset = 0,
        int $limit = 20,
        ?object $user = new stdClass,
        bool $includeHelp = true,
    ): SiteSearchResultDTO {
        return $this->app->make(MeilisearchSiteSearch::class)->search(new SiteSearchQueryDTO(
            query: $query,
            audiences: [SearchAudience::Public, SearchAudience::Authenticated],
            types: $types,
            type: $type,
            offset: $offset,
            limit: $limit,
            user: $user,
            includeHelp: $includeHelp,
        ));
    }

    /**
     * Records every multi-search; federated requests get $federated, the others $counts.
     *
     * @param  array<string, mixed>  $federated
     * @param  array<string, mixed>  $counts
     */
    private function engineAnswers(array $federated, array $counts = ['results' => []]): void
    {
        $client = Mockery::mock(Client::class);
        $client->shouldReceive('multiSearch')->andReturnUsing(
            function (array $queries, ?MultiSearchFederation $federation = null) use ($federated, $counts): array {
                $this->calls[] = [
                    'queries' => array_values(array_map(static fn (SearchQuery $query): array => $query->toArray(), $queries)),
                    'federation' => $federation?->toArray(),
                ];

                return $federation instanceof MultiSearchFederation ? $federated : $counts;
            },
        );

        $this->app->instance(Client::class, $client);
    }

    private function withholding(SnippetWithholdingSearchSource $source): SnippetWithholdingSearchSource
    {
        $this->app->instance(SnippetWithholdingSearchSource::class, $source);
        $this->app->make(SearchSourceRegistryInterface::class)->register(SnippetWithholdingSearchSource::class);

        return $source;
    }

    private function checking(CheckingSearchSource $source): CheckingSearchSource
    {
        $this->app->instance(CheckingSearchSource::class, $source);
        $this->app->make(SearchSourceRegistryInterface::class)->register(CheckingSearchSource::class);

        return $source;
    }

    /**
     * @param  list<Guide>  $guides
     */
    private function visibleGuides(array $guides): void
    {
        $this->app->instance(GuideVisibilityServiceInterface::class, new readonly class($guides) implements GuideVisibilityServiceInterface
        {
            /**
             * @param  list<Guide>  $guides
             */
            public function __construct(private array $guides) {}

            public function visibleGuides(object $user, GuideAudience $audience): array
            {
                return $this->guides;
            }

            public function findVisible(object $user, GuideId $id, GuideAudience $audience): ?Guide
            {
                return null;
            }

            public function visibleCategories(object $user, GuideAudience $audience): array
            {
                return [[
                    'category' => new KnowledgeCategory('getting-started', null, GuideAudience::Site, 10, 'heroicon-o-sparkles', 'knowledge.categories.getting-started'),
                    'guideCount' => count($this->guides),
                ]];
            }
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function document(array $attributes): string
    {
        return SearchDocumentModel::query()->create([
            'type' => 'events',
            'source_id' => (string) Str::uuid(),
            'body' => '',
            'url' => '/'.Str::uuid(),
            'audience' => SearchAudience::Public->value,
            'locale' => 'es',
            ...$attributes,
        ])->id;
    }

    /**
     * @param  array<string, mixed>  $formatted
     * @return array<string, mixed>
     */
    private function documentHit(string $id, array $formatted): array
    {
        return ['id' => $id, '_formatted' => $formatted, '_federation' => ['indexUid' => self::DOCUMENTS, 'queriesPosition' => 0]];
    }

    /**
     * @param  array<string, mixed>  $formatted
     * @return array<string, mixed>
     */
    private function guideHit(string $guideId, array $formatted): array
    {
        return ['guide_id' => $guideId, 'locale' => 'es', '_formatted' => $formatted, '_federation' => ['indexUid' => self::GUIDES, 'queriesPosition' => 2]];
    }
}
