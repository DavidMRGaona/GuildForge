<?php

declare(strict_types=1);

namespace Tests\Integration\Filament\Media\Sources;

use App\Application\Media\Services\MediaCatalogInterface;
use App\Application\Media\Services\MediaDeletionServiceInterface;
use App\Application\Media\Services\MediaFileIdResolverInterface;
use App\Application\Media\Services\MediaSourceRegistryInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Media\Enums\MediaDeletionRefusal;
use App\Domain\Media\ValueObjects\MediaFileId;
use App\Filament\Media\Sources\RichTextMediaSource;
use App\Filament\Pages\Settings\AboutPageSettings;
use App\Filament\Pages\Settings\LegalPagesSettings;
use App\Filament\Resources\ArticleResource;
use App\Filament\Resources\EventResource;
use App\Filament\Resources\KnowledgeGuideResource;
use App\Infrastructure\Knowledge\Persistence\Eloquent\Models\KnowledgeGuideModel;
use App\Infrastructure\Media\Persistence\Eloquent\Models\MediaDeletionModel;
use App\Infrastructure\Media\Persistence\Eloquent\Models\MediaFileModel;
use App\Infrastructure\Media\Persistence\Eloquent\Models\MediaUsageModel;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\Media\InMemoryMediaCatalog;
use Tests\TestCase;

final class RichTextMediaSourceTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use LazilyRefreshDatabase;

    /** Delivery URL base of this site (the test prefix is the default one, guildforge) */
    private const string BASE = 'https://res.cloudinary.com/demo/image/upload/';

    private function source(): RichTextMediaSource
    {
        return app(RichTextMediaSource::class);
    }

    /**
     * @return list<array{0: string, 1: string, 2: string, 3: string}> file id, record id, role and title of every usage
     */
    private function usages(): array
    {
        $rows = [];

        foreach ($this->source()->usages() as $usage) {
            $id = app(MediaFileIdResolverInterface::class)->fromStoredPath($usage->storedPath);
            $rows[] = [$id->value ?? '', $usage->recordId, $usage->role, $usage->title];
        }

        sort($rows);

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $conditions
     */
    private function siteGuide(string $body, string $source = 'site', array $conditions = []): KnowledgeGuideModel
    {
        return KnowledgeGuideModel::query()->create([
            'guide_id' => $source === 'site' ? 'site.normas-'.Str::random(6) : 'core.site.example-'.Str::random(6),
            'locale' => 'es',
            'source' => $source,
            'module' => null,
            'audience' => 'site',
            'category_id' => 'community',
            'sort_order' => 10,
            'title' => 'Normas del local',
            'summary' => 'Resumen',
            'keywords' => [],
            'body_format' => 'html',
            'body' => $body,
            'body_text' => 'Cuerpo.',
            'conditions' => $conditions,
            'related' => [],
            'featured' => false,
            'content_hash' => str_repeat('b', 40),
            'active' => true,
        ]);
    }

    public function test_declares_its_type_label_and_claims_the_editor_folders_of_its_texts(): void
    {
        $source = $this->source();

        $this->assertSame('rich_text', $source->type());
        $this->assertSame('Textos', $source->label());
        // «Nosotros», the footer and the articles' editor images have their own sources (core#838)
        $this->assertSame(['events/content/', 'knowledge/content/', 'legal/content/'], $source->folders());
        $this->assertSame([], $source->excludedSubfolders());
        $this->assertFalse($source->hidden());
    }

    public function test_it_is_registered_and_claims_only_the_editor_folders(): void
    {
        $registry = app(MediaSourceRegistryInterface::class);

        $this->assertInstanceOf(RichTextMediaSource::class, $registry->source('rich_text'));
        $this->assertSame('rich_text', $registry->claimingSource(new MediaFileId('events/content/2026/11/a'))?->type());
        $this->assertSame('events', $registry->claimingSource(new MediaFileId('events/2026/11/a'))?->type());
    }

    public function test_a_pasted_delivery_url_counts(): void
    {
        $event = EventModel::factory()->create([
            'title' => 'Torneo de otoño',
            'description' => '<p>Mira:</p><img src="'.self::BASE.'guildforge/events/2026/11/a.jpg" alt="">',
        ]);

        $this->assertTrue($this->source()->usesFile(new MediaFileId('events/2026/11/a')));
        $this->assertFalse($this->source()->usesFile(new MediaFileId('events/2026/11/a2')));
        $this->assertFalse($this->source()->usesFile(new MediaFileId('events/2026/11/A')));
        $this->assertSame([['events/2026/11/a', 'events:'.$event->id, 'En el texto', 'Torneo de otoño']], $this->usages());
    }

    public function test_a_url_with_transformation_and_version_counts(): void
    {
        $article = ArticleModel::factory()->create([
            'title' => 'Crónica',
            'content' => '<p><a href="'.self::BASE.'c_fill,w_300,h_200/v1700000000/guildforge/articles/x.png">foto</a></p>',
        ]);

        $this->assertTrue($this->source()->usesFile(new MediaFileId('articles/x')));
        $this->assertSame([['articles/x', 'articles:'.$article->id, 'En el texto', 'Crónica']], $this->usages());
    }

    public function test_a_bare_url_in_the_text_counts(): void
    {
        EventModel::factory()->create([
            'description' => '<p>El cartel está en '.self::BASE.'v12/guildforge/events/cartel.webp. ¡Compártelo!</p>',
        ]);

        $this->assertTrue($this->source()->usesFile(new MediaFileId('events/cartel')));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function bareUrlsWithoutExtension(): iterable
    {
        $url = self::BASE.'v12/guildforge/events/2026/11/0b6f2c4e-5d1a-4c3b-9e7f-1a2b3c4d5e6f';

        yield 'inside guillemets' => ['<p>Mira «'.$url.'» antes del sábado.</p>'];
        yield 'inside curly quotes' => ['<p>El cartel: “'.$url.'”.</p>'];
        yield 'before a non-breaking space' => ['<p>'.$url.'&nbsp;ahora mismo</p>'];
        yield 'before an ellipsis' => ['<p>Está en '.$url.'… o eso creo</p>'];
        yield 'at the end of a paragraph' => ['<p>Está en '.$url.'</p><p>Otro párrafo</p>'];
    }

    #[DataProvider('bareUrlsWithoutExtension')]
    public function test_a_bare_url_without_extension_ends_where_the_url_ends(string $html): void
    {
        $event = EventModel::factory()->create(['title' => 'Cartel', 'description' => $html]);
        $file = 'events/2026/11/0b6f2c4e-5d1a-4c3b-9e7f-1a2b3c4d5e6f';

        $this->assertTrue($this->source()->usesFile(new MediaFileId($file)));
        $this->assertContains([$file, 'events:'.$event->id, 'En el texto', 'Cartel'], $this->usages());
    }

    public function test_a_text_the_pattern_cannot_read_fails_instead_of_looking_unused(): void
    {
        // Settings from memory: the query builder also relies on PCRE and would fail first
        $settings = Mockery::mock(SettingsServiceInterface::class);
        $settings->shouldReceive('get')->with('legal_terms_content')->andReturn('<img src="'.self::BASE.'guildforge/events/a.jpg">');
        $this->app->instance(SettingsServiceInterface::class, $settings);
        $source = $this->source();
        $jit = ini_get('pcre.jit');
        $limit = ini_get('pcre.backtrack_limit');
        // Any match now fails with a PCRE error, as a huge text could
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '0');

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('could not be read for media URLs');
            $source->usagesFor('settings:legal_terms_content');
        } finally {
            ini_set('pcre.jit', (string) $jit);
            ini_set('pcre.backtrack_limit', (string) $limit);
        }
    }

    public function test_a_srcset_and_an_encoded_url_count(): void
    {
        EventModel::factory()->create([
            'description' => '<img srcset="'.self::BASE.'w_400/guildforge/events/small.jpg 1x, '.self::BASE.'w_800/guildforge/events/big.jpg 2x">'
                .'<img src="'.self::BASE.'guildforge/events/con%20espacio.jpg">',
        ]);
        $source = $this->source();

        $this->assertTrue($source->usesFile(new MediaFileId('events/small')));
        $this->assertTrue($source->usesFile(new MediaFileId('events/big')));
        $this->assertTrue($source->usesFile(new MediaFileId('events/con espacio')));
    }

    public function test_a_url_of_another_prefix_does_not_count(): void
    {
        EventModel::factory()->create([
            'description' => '<img src="'.self::BASE.'guildforge-smoke/events/a.jpg"><img src="https://example.com/guildforge/events/a.jpg">',
        ]);

        $this->assertFalse($this->source()->usesFile(new MediaFileId('events/a')));
        $this->assertSame([], $this->usages());
    }

    public function test_a_legal_text_in_the_settings_counts(): void
    {
        app(SettingsServiceInterface::class)->set('legal_terms_content', '<p><img src="'.self::BASE.'guildforge/branding/firma.png"></p>');

        $this->assertTrue($this->source()->usesFile(new MediaFileId('branding/firma')));
        $this->assertSame([['branding/firma', 'settings:legal_terms_content', 'En el texto', 'Términos y condiciones']], $this->usages());
        $this->assertCount(1, $this->source()->usagesFor('settings:legal_terms_content'));
        $this->assertSame([], $this->source()->usagesFor('settings:guild_name'));
    }

    public function test_a_legal_text_is_read_from_the_table_when_deciding_a_deletion(): void
    {
        $settings = app(SettingsServiceInterface::class);
        $settings->set('legal_notice_content', '<p>Sin imágenes</p>');
        // Cached by this request, as another request may still have it
        $this->assertSame('<p>Sin imágenes</p>', $settings->get('legal_notice_content'));
        // Written by another request: this one's cache lags behind
        SettingModel::query()->where('key', 'legal_notice_content')
            ->update(['value' => '<p><img src="'.self::BASE.'guildforge/legal/content/2026/11/firma.png"></p>']);

        $this->assertTrue($this->source()->usesFile(new MediaFileId('legal/content/2026/11/firma')));
    }

    public function test_the_about_history_counts(): void
    {
        app(SettingsServiceInterface::class)->set('about_history', '<p><img src="'.self::BASE.'guildforge/about/local.jpg"></p>');

        $this->assertTrue($this->source()->usesFile(new MediaFileId('about/local')));
    }

    public function test_the_body_of_a_site_guide_counts_and_an_official_one_is_not_read(): void
    {
        $guide = $this->siteGuide('<p><img src="'.self::BASE.'guildforge/events/guia.jpg"></p>');
        $this->siteGuide('<p><img src="'.self::BASE.'guildforge/events/oficial.jpg"></p>', source: 'core');

        $this->assertTrue($this->source()->usesFile(new MediaFileId('events/guia')));
        $this->assertFalse($this->source()->usesFile(new MediaFileId('events/oficial')));
        $this->assertSame([['events/guia', 'guides:'.$guide->id, 'En el texto', 'Normas del local']], $this->usages());
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function restrictingConditions(): iterable
    {
        yield 'a permission' => [['permissions' => ['any' => ['events.update']]]];
        yield 'a capability' => [['capabilities' => ['gametables.campaigns']]];
        yield 'association members only' => [['association_member' => true]];
        yield 'a module' => [['modules' => ['game-tables']]];
    }

    /**
     * @param  array<string, mixed>  $conditions
     */
    #[DataProvider('restrictingConditions')]
    public function test_the_images_of_a_guide_not_everybody_sees_are_hidden_but_still_used(array $conditions): void
    {
        // Only some people may read it: whoever opens the library may not be one of them (core#838)
        $guide = $this->siteGuide('<p><img src="'.self::BASE.'guildforge/knowledge/content/2026/11/r.jpg"></p>', conditions: $conditions);

        $this->assertTrue($this->source()->usesFile(new MediaFileId('knowledge/content/2026/11/r')));
        $usage = $this->source()->usagesFor('guides:'.$guide->id)[0];
        $this->assertTrue($usage->hidden);
        $this->assertSame('Normas del local', $usage->title);
    }

    public function test_the_images_of_a_guide_without_conditions_are_shown(): void
    {
        $guide = $this->siteGuide('<p><img src="'.self::BASE.'guildforge/knowledge/content/2026/11/o.jpg"></p>');

        $this->assertFalse($this->source()->usagesFor('guides:'.$guide->id)[0]->hidden);
    }

    public function test_a_guide_whose_conditions_cannot_be_read_hides_its_images(): void
    {
        $guide = $this->siteGuide('<p><img src="'.self::BASE.'guildforge/knowledge/content/2026/11/u.jpg"></p>');
        // Written by other means: not the JSON list the model casts
        KnowledgeGuideModel::query()->whereKey($guide->id)->toBase()->update(['conditions' => '"not a list"']);

        $this->assertTrue($this->source()->usagesFor('guides:'.$guide->id)[0]->hidden);
    }

    public function test_usages_for_one_record_and_unknown_records(): void
    {
        $event = EventModel::factory()->create([
            'description' => '<img src="'.self::BASE.'guildforge/events/a.jpg"><img src="'.self::BASE.'guildforge/events/b.jpg">',
        ]);
        $source = $this->source();

        $this->assertCount(2, $source->usagesFor('events:'.$event->id));
        $this->assertSame([], $source->usagesFor('events:'.Str::uuid()->toString()));
        $this->assertSame([], $source->usagesFor('events:not-a-uuid'));
        $this->assertSame([], $source->usagesFor('users:'.$event->id));
        $this->assertSame([], $source->usagesFor($event->id));
    }

    public function test_the_same_file_twice_in_one_text_is_one_usage(): void
    {
        EventModel::factory()->create([
            'description' => '<img src="'.self::BASE.'guildforge/events/a.jpg"><a href="'.self::BASE.'v3/guildforge/events/a.jpg">ver</a>',
        ]);

        $this->assertCount(1, $this->usages());
    }

    public function test_edit_url_follows_each_record_permission(): void
    {
        $event = EventModel::factory()->create();
        $article = ArticleModel::factory()->create();
        $guide = $this->siteGuide('<p>x</p>');
        $source = $this->source();

        $events = $this->editorWithPermissions(['events.update']);
        $articles = $this->editorWithPermissions(['articles.update']);
        $knowledge = $this->editorWithPermissions(['knowledge.manage']);
        $pages = $this->editorWithPermissions(['pages.manage']);
        $nobody = $this->editorWithPermissions([]);

        $this->assertSame(EventResource::getUrl('edit', ['record' => $event]), $source->editUrl('events:'.$event->id, $events));
        $this->assertNull($source->editUrl('events:'.$event->id, $nobody));
        $this->assertSame(ArticleResource::getUrl('edit', ['record' => $article]), $source->editUrl('articles:'.$article->id, $articles));
        $this->assertNull($source->editUrl('articles:'.$article->id, $events));
        $this->assertSame(KnowledgeGuideResource::getUrl('edit', ['record' => $guide]), $source->editUrl('guides:'.$guide->id, $knowledge));
        $this->assertNull($source->editUrl('guides:'.$guide->id, $nobody));
        $this->assertSame(LegalPagesSettings::getUrl(), $source->editUrl('settings:legal_privacy_content', $pages));
        $this->assertSame(AboutPageSettings::getUrl(), $source->editUrl('settings:about_history', $pages));
        $this->assertNull($source->editUrl('settings:about_history', $nobody));
        $this->assertNull($source->editUrl('settings:guild_name', $pages));
        $this->assertNull($source->editUrl('nothing', $pages));
    }

    public function test_the_deletion_service_refuses_a_file_pasted_in_a_text(): void
    {
        Carbon::setTestNow('2026-11-10 12:00:00');
        config(['media.delete_enabled' => true]);
        $catalog = new InMemoryMediaCatalog;
        $this->app->instance(MediaCatalogInterface::class, $catalog);
        $catalog->add('events/2026/11/a', uploadedAt: '2026-10-01 10:00:00');
        MediaFileModel::query()->create([
            'file_id' => 'events/2026/11/a',
            'resource_type' => 'image',
            'folder' => 'events/2026/11/',
            'format' => 'jpg',
            'bytes' => 1000,
            'uploaded_at' => Carbon::parse('2026-10-01 10:00:00'),
            'last_seen_at' => Carbon::now(),
        ]);
        EventModel::factory()->create(['description' => '<p><img src="'.self::BASE.'guildforge/events/2026/11/a.jpg"></p>']);
        // The index lags behind: only the live check knows about the text
        MediaUsageModel::query()->delete();

        $result = app(MediaDeletionServiceInterface::class)->delete(
            [new MediaFileId('events/2026/11/a')],
            $this->editorWithPermissions(['media.view_any', 'media.delete']),
        );

        $this->assertSame(0, $result->deleted);
        $this->assertSame(['events/2026/11/a' => MediaDeletionRefusal::InUse], $result->refused);
        $this->assertArrayHasKey('events/2026/11/a', $catalog->assets);
        $this->assertSame(0, MediaDeletionModel::query()->count());
    }

    public function test_saving_a_text_indexes_its_usages(): void
    {
        $event = EventModel::factory()->create(['description' => '<img src="'.self::BASE.'guildforge/events/a.jpg">']);

        $this->assertTrue(MediaUsageModel::query()
            ->where('source_type', 'rich_text')
            ->where('record_id', 'events:'.$event->id)
            ->where('file_id', 'events/a')
            ->exists());

        $event->update(['description' => '<p>Sin imagen</p>']);

        $this->assertFalse(MediaUsageModel::query()->where('source_type', 'rich_text')->exists());
    }

    public function test_saving_a_site_guide_indexes_its_usages(): void
    {
        $guide = $this->siteGuide('<img src="'.self::BASE.'guildforge/events/guia.jpg">');

        $this->assertTrue(MediaUsageModel::query()
            ->where('source_type', 'rich_text')
            ->where('record_id', 'guides:'.$guide->id)
            ->exists());
    }

    public function test_the_text_of_a_draft_hidden_from_the_panel_still_counts(): void
    {
        $draft = ArticleModel::factory()->proposal()->create([
            'title' => 'Borrador',
            'content' => '<p><img src="'.self::BASE.'guildforge/articles/2026/11/d.jpg" alt=""></p>',
        ]);

        $this->assertTrue($this->source()->usesFile(new MediaFileId('articles/2026/11/d')));
        // Its author's alone until submitted: neither its image nor its title is shown (core#837)
        $this->assertSame([['articles/2026/11/d', 'articles:'.$draft->id, 'En el texto', 'Propuesta sin enviar']], $this->usages());
        $this->assertTrue($this->source()->usagesFor('articles:'.$draft->id)[0]->hidden);
        $this->assertNull($this->source()->editUrl('articles:'.$draft->id, $this->editorWithPermissions(['articles.update'])));
    }

    public function test_a_submitted_proposal_is_shown_with_its_title(): void
    {
        $proposal = ArticleModel::factory()->proposal()->create([
            'title' => 'Propuesta enviada',
            'content' => '<p><img src="'.self::BASE.'guildforge/articles/2026/11/s.jpg" alt=""></p>',
            'submitted_at' => now(),
        ]);

        $usage = $this->source()->usagesFor('articles:'.$proposal->id)[0];
        $this->assertSame('Propuesta enviada', $usage->title);
        $this->assertFalse($usage->hidden);
    }

    private function legalVersion(string $content, string $page = 'aviso-legal'): string
    {
        $id = (string) Str::uuid7();
        DB::table('legal_page_versions')->insert(['id' => $id, 'page' => $page, 'kind' => 'own', 'reason' => 'saved', 'content' => $content, 'rendered' => $content, 'published' => true, 'fingerprint' => str_repeat('a', 64), 'created_at' => '2026-01-01 10:00:00']);

        return $id;
    }

    public function test_an_old_version_of_a_legal_page_still_uses_its_images(): void
    {
        $id = $this->legalVersion('<p><img src="'.self::BASE.'guildforge/legal/content/2026/01/old.png" data-id="legal/content/2026/01/old.png"></p>');

        $this->assertTrue($this->source()->usesFile(new MediaFileId('legal/content/2026/01/old')));
        $this->assertFalse($this->source()->usesFile(new MediaFileId('legal/content/2026/01/other')));
        $this->assertContains('legal_versions:'.$id, array_column($this->usages(), 1));
        $this->assertCount(1, $this->source()->usagesFor('legal_versions:'.$id));
        $this->assertSame([], $this->source()->usagesFor('legal_versions:not-an-id'));
    }

    public function test_the_edit_link_of_a_version_leads_to_the_legal_pages_only_for_whoever_manages_them(): void
    {
        $id = $this->legalVersion('<p>Texto</p>');

        $this->assertSame(LegalPagesSettings::getUrl(), $this->source()->editUrl('legal_versions:'.$id, $this->editorWithPermissions(['pages.manage'])));
        $this->assertNull($this->source()->editUrl('legal_versions:'.$id, $this->editorWithPermissions(['events.view_any'])));
    }

    public function test_the_section_of_the_association_in_the_privacy_policy_counts_whichever_mode_it_is_in(): void
    {
        $settings = app(SettingsServiceInterface::class);
        $settings->set('legal_privacy_mode', 'own');
        $settings->set('legal_privacy_addendum', '<p><img src="'.self::BASE.'guildforge/legal/content/2026/12/sello.png"></p>');

        $this->assertTrue($this->source()->usesFile(new MediaFileId('legal/content/2026/12/sello')));
        $this->assertSame([['legal/content/2026/12/sello', 'settings:legal_privacy_addendum', 'En el texto', 'Política de privacidad · Apartado de la asociación']], $this->usages());
        $this->assertCount(1, $this->source()->usagesFor('settings:legal_privacy_addendum'));
    }
}
