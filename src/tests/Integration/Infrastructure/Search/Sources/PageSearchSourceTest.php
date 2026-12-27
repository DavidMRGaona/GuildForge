<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Search\Sources;

use App\Application\Search\Services\SearchIndexerInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use App\Infrastructure\Search\Observers\RefreshPageSearchDocumentsObserver;
use App\Infrastructure\Search\Sources\PageSearchSource;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PageSearchSourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private SettingsServiceInterface $settings;

    protected function setUp(): void
    {
        parent::setUp();

        $this->settings = $this->app->make(SettingsServiceInterface::class);
    }

    public function test_about_page_document_has_plain_text_and_its_own_url(): void
    {
        $this->settings->set('about_tagline', 'Juegos de rol y miniaturas');
        $this->settings->set('about_history', '<h2>Nuestra historia</h2><p>Fundada <strong>en 1999</strong></p><script>alert(1)</script>');
        $this->settings->set('about_activities', json_encode([['icon' => 'dice', 'title' => 'Torneos', 'description' => 'Cada mes']], JSON_THROW_ON_ERROR));
        $this->settings->set('join_steps', json_encode([['title' => 'Escríbenos', 'description' => 'Ven un jueves']], JSON_THROW_ON_ERROR));

        $source = $this->app->make(PageSearchSource::class);
        $document = $source->document('about');

        $this->assertNotNull($document);
        $this->assertSame('Sobre nosotros', $document->title);
        $this->assertSame('/nosotros', $document->url);
        $this->assertStringContainsString('Juegos de rol y miniaturas', $document->body);
        $this->assertStringContainsString('Nuestra historia Fundada en 1999', $document->body);
        $this->assertStringContainsString('Torneos Cada mes', $document->body);
        $this->assertStringContainsString('Escríbenos Ven un jueves', $document->body);
        $this->assertStringNotContainsString('<', $document->body);
        $this->assertStringNotContainsString('alert', $document->body);
        $this->assertSame('pages', $source->type());
        $this->assertSame('Páginas', $source->label());
        $this->assertSame('Página', $source->itemLabel());
        $this->assertNull($source->pastLabel());
    }

    public function test_published_legal_page_document_has_its_text_without_html(): void
    {
        $this->settings->set('legal_entity_name', 'Asociación Dados');
        $this->settings->set('legal_privacy_published', '1');
        $this->settings->set('legal_privacy_content', '<h2>Datos</h2><p>Responsable: {{nombre}}</p>');

        $document = $this->app->make(PageSearchSource::class)->document('politica-de-privacidad');

        $this->assertNotNull($document);
        $this->assertSame('Política de privacidad', $document->title);
        $this->assertSame('/politica-de-privacidad', $document->url);
        $this->assertSame('Datos Responsable: Asociación Dados', $document->body);
    }

    public function test_unpublished_or_unknown_pages_have_no_document(): void
    {
        $this->settings->set('legal_notice_published', '0');
        $this->settings->set('legal_notice_content', '<p>Texto</p>');

        $source = $this->app->make(PageSearchSource::class);

        $this->assertNull($source->document('aviso-legal'));
        $this->assertNull($source->document('politica-de-cookies'));
        $this->assertNull($source->document('no-existe'));
        $this->assertNull($source->document(''));
    }

    public function test_documents_lists_about_and_only_published_legal_pages(): void
    {
        $this->settings->set('legal_terms_published', '1');
        $this->settings->set('legal_terms_content', '<p>Condiciones</p>');
        $this->settings->set('legal_cookies_published', '0');

        $ids = array_map(
            static fn ($document): string => $document->id,
            [...$this->app->make(PageSearchSource::class)->documents()],
        );

        $this->assertSame(['about', 'terminos-y-condiciones'], $ids);
    }

    public function test_a_check_keeps_only_pages_that_are_still_visible(): void
    {
        $this->settings->set('legal_privacy_content', '<p>Texto</p>');
        $this->settings->set('legal_privacy_published', '1');
        $this->settings->set('legal_notice_published', '0');

        $source = $this->app->make(PageSearchSource::class);

        $visible = $source->visibleSearchHits(['aviso-legal', 'politica-de-privacidad', 'about', 'otra'], null);

        $this->assertEqualsCanonicalizing(['politica-de-privacidad', 'about'], $visible);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function aboutKeys(): array
    {
        return [
            'tagline' => ['about_tagline', 'Un eslogan'],
            'history' => ['about_history', '<p>Nueva</p>'],
            'activities' => ['about_activities', '[]'],
            'join steps' => ['join_steps', '[]'],
        ];
    }

    #[DataProvider('aboutKeys')]
    public function test_saving_an_about_setting_refreshes_its_document_once(string $key, string $value): void
    {
        $indexer = $this->indexerSpy();

        $this->settings->set($key, $value);

        $indexer->shouldHaveReceived('refresh')->with('pages', 'about')->once();
        $indexer->shouldHaveReceived('refresh')->once();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function legalKeys(): array
    {
        return [
            'content' => ['legal_cookies_content', '<p>Texto</p>'],
            'published' => ['legal_cookies_published', '1'],
        ];
    }

    #[DataProvider('legalKeys')]
    public function test_saving_a_legal_setting_refreshes_that_page_only_once(string $key, string $value): void
    {
        $indexer = $this->indexerSpy();

        $this->settings->set($key, $value);

        $indexer->shouldHaveReceived('refresh')->with('pages', 'politica-de-cookies')->once();
        $indexer->shouldHaveReceived('refresh')->once();
    }

    public function test_changing_the_entity_data_refreshes_every_legal_page_once(): void
    {
        $indexer = $this->indexerSpy();

        $this->settings->set('legal_entity_name', 'Otra');

        foreach (['politica-de-privacidad', 'aviso-legal', 'politica-de-cookies', 'terminos-y-condiciones'] as $slug) {
            $indexer->shouldHaveReceived('refresh')->with('pages', $slug)->once();
        }
        $indexer->shouldHaveReceived('refresh')->times(4);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function usageTextKeys(): array
    {
        return [
            'tool name' => ['analytics_tool_name', 'Herramienta de ejemplo'],
            'hosted in' => ['analytics_tool_hosted_in', 'la Unión Europea'],
            'provider' => ['analytics_tool_provider', 'Proveedor de ejemplo'],
            'outside the EEA' => ['analytics_tool_provider_outside_eea', '1'],
            'months kept' => ['analytics_retention_months', '12'],
            'rejected proposals' => ['proposals_rejected_retention_days', '30'],
        ];
    }

    #[DataProvider('usageTextKeys')]
    public function test_the_data_the_policy_reads_when_shown_refresh_every_legal_page_once(string $key, string $value): void
    {
        $indexer = $this->indexerSpy();

        $this->settings->set($key, $value);

        foreach (['politica-de-privacidad', 'aviso-legal', 'politica-de-cookies', 'terminos-y-condiciones'] as $slug) {
            $indexer->shouldHaveReceived('refresh')->with('pages', $slug)->once();
        }
        $indexer->shouldHaveReceived('refresh')->times(4);
    }

    public function test_saving_the_same_value_again_refreshes_nothing(): void
    {
        $this->settings->set('about_tagline', 'Igual');
        $indexer = $this->indexerSpy();

        $this->settings->set('about_tagline', 'Igual');

        $indexer->shouldNotHaveReceived('refresh');
    }

    public function test_a_burst_of_settings_saved_together_refreshes_each_document_once_at_the_end(): void
    {
        $indexer = $this->indexerSpy();
        $pages = $this->app->make(RefreshPageSearchDocumentsObserver::class);

        $pages->hold();
        $this->settings->set('legal_entity_name', 'Una');
        $this->settings->set('legal_entity_cif', 'B1');
        $this->settings->set('legal_privacy_content', '<p>Texto</p>');
        $this->settings->set('about_tagline', 'Eslogan');
        $this->settings->set('about_history', '<p>Historia</p>');
        $indexer->shouldNotHaveReceived('refresh');

        $pages->release();

        $indexer->shouldHaveReceived('refresh')->times(5);
        foreach (['about', 'politica-de-privacidad', 'aviso-legal', 'politica-de-cookies', 'terminos-y-condiciones'] as $id) {
            $indexer->shouldHaveReceived('refresh')->with('pages', $id)->once();
        }
    }

    public function test_the_refresh_runs_after_the_settings_cache_is_renewed(): void
    {
        $this->settings->set('about_tagline', 'Antiguo');
        $this->settings->get('about_tagline');
        $seen = null;
        $indexer = Mockery::mock(SearchIndexerInterface::class);
        $indexer->shouldReceive('refresh')->andReturnUsing(function () use (&$seen): void {
            $seen = $this->app->make(SettingsServiceInterface::class)->get('about_tagline');
        });
        $this->app->instance(SearchIndexerInterface::class, $indexer);

        $this->settings->set('about_tagline', 'Nuevo');

        $this->assertSame('Nuevo', $seen);
    }

    public function test_unrelated_settings_refresh_nothing(): void
    {
        $indexer = $this->indexerSpy();

        $this->settings->set('contact_email', 'a@example.test');

        $indexer->shouldNotHaveReceived('refresh');
        $indexer->shouldNotHaveReceived('forget');
    }

    public function test_deleting_a_legal_setting_refreshes_so_the_page_leaves_the_index(): void
    {
        $this->settings->set('legal_privacy_published', '1');
        $indexer = $this->indexerSpy();

        SettingModel::query()->where('key', 'legal_privacy_published')->first()?->delete();

        $indexer->shouldHaveReceived('refresh')->with('pages', 'politica-de-privacidad')->once();
        $indexer->shouldHaveReceived('refresh')->once();
    }

    private function indexerSpy(): MockInterface
    {
        $indexer = Mockery::spy(SearchIndexerInterface::class);
        $this->app->instance(SearchIndexerInterface::class, $indexer);

        return $indexer;
    }
}
