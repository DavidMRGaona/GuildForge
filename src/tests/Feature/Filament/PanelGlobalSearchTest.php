<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Domain\Navigation\Enums\MenuLocation;
use App\Filament\Resources\ArticleResource;
use App\Filament\Resources\HeroSlideResource;
use App\Filament\Resources\KnowledgeGuideResource;
use App\Filament\Resources\MenuItemResource;
use App\Filament\Resources\RoleResource;
use App\Filament\Resources\TagResource;
use App\Infrastructure\Knowledge\Persistence\Eloquent\Models\KnowledgeGuideModel;
use App\Infrastructure\Navigation\Persistence\Eloquent\Models\MenuItemModel;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\HeroSlideModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\Resources\Resource as FilamentResource;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\Filament\AdminPanel;
use Tests\Support\Filament\AssertsGlobalSearchConvention;
use Tests\Support\Filament\GlobalSearch\LowercaseLabelFixtureResource;
use Tests\Support\Filament\GlobalSearch\UnsearchedFixtureResource;
use Tests\TestCase;

/**
 * The panel's search (Cmd/Ctrl+K) finds what the panel lists (core#978): every resource says what
 * it is searched by, a result the viewer may only list leads to the list searched by its title
 * instead of vanishing, and group titles start with a capital letter whatever the plural label.
 */
final class PanelGlobalSearchTest extends TestCase
{
    use AssertsGlobalSearchConvention;
    use CreatesUsersWithPermissions;
    use LazilyRefreshDatabase;

    public function test_every_core_resource_says_how_the_panel_search_finds_it(): void
    {
        $this->assertPanelResourcesDeclareGlobalSearch('App\\');
    }

    public function test_the_convention_catches_a_resource_searched_by_nothing(): void
    {
        AdminPanel::get()->resources([UnsearchedFixtureResource::class]);

        $this->expectException(AssertionFailedError::class);

        $this->assertPanelResourcesDeclareGlobalSearch(UnsearchedFixtureResource::class);
    }

    /**
     * @return array<string, array{class-string<FilamentResource>, Closure(): string}>
     */
    public static function coreRecords(): array
    {
        return [
            'tags' => [TagResource::class, static fn (): string => TagModel::factory()->create(['name' => 'Zzq escaramuzas'])->name],
            'roles' => [RoleResource::class, static fn (): string => RoleModel::query()->create(['name' => 'zzq-junta', 'display_name' => 'Zzq junta directiva'])->display_name],
            'help guides' => [KnowledgeGuideResource::class, static fn (): string => self::siteGuide('Zzq normas del local')->title],
            'menu items' => [MenuItemResource::class, static fn (): string => MenuItemModel::factory()->create(['label' => 'Zzq ludoteca'])->label],
            'hero slides' => [HeroSlideResource::class, static fn (): string => HeroSlideModel::factory()->create(['title' => 'Zzq jornadas de otoño'])->title],
        ];
    }

    /**
     * @param  class-string<FilamentResource>  $resource
     * @param  Closure(): string  $create
     */
    #[DataProvider('coreRecords')]
    public function test_a_core_record_is_found_by_its_title(string $resource, Closure $create): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $title = $create();

        $results = $this->search('Zzq');

        $group = Str::ucfirst($resource::getPluralModelLabel());
        $this->assertArrayHasKey($group, $results);
        $this->assertSame([$title], $this->titles($results, $resource));
    }

    public function test_a_role_is_found_by_its_name_too(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        RoleModel::query()->create(['name' => 'zzq-junta', 'display_name' => 'Junta directiva']);

        $results = $this->search('zzq-junta');

        $this->assertSame(['Junta directiva'], $this->titles($results, RoleResource::class));
    }

    public function test_a_menu_item_says_where_it_is_and_a_tag_says_its_parent(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        MenuItemModel::factory()->create(['label' => 'Zzq ludoteca', 'location' => MenuLocation::Header]);
        $parent = TagModel::factory()->create(['name' => 'Juegos de mesa']);
        TagModel::factory()->create(['name' => 'Zzq eurogames', 'parent_id' => $parent->id]);

        $results = $this->search('Zzq');

        $menuItem = $this->only($results, MenuItemResource::class);
        $this->assertSame(
            [__('filament.menu_items.fields.location') => __('filament.menu_items.locations.header')],
            $menuItem->details,
        );

        $tag = $this->only($results, TagResource::class);
        $this->assertSame([__('filament.tags.fields.parent') => 'Juegos de mesa'], $tag->details);
    }

    public function test_a_result_the_viewer_may_edit_opens_its_edit_page(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $article = ArticleModel::factory()->create(['title' => 'Crónica del torneo']);

        $result = $this->only($this->search('Crónica'), ArticleResource::class);

        $this->assertSame(ArticleResource::getUrl('edit', ['record' => $article]), $result->url);
    }

    public function test_a_result_the_viewer_may_only_list_leads_to_the_list_searched_by_its_title(): void
    {
        $this->actingAs($this->editorWithPermissions(['articles.view_any']));
        ArticleModel::factory()->create(['title' => 'Crónica del torneo']);

        $result = $this->only($this->search('Crónica'), ArticleResource::class);

        $this->assertSame(ArticleResource::getUrl('index', ['search' => 'Crónica del torneo']), $result->url);
    }

    public function test_a_record_the_viewer_may_see_but_not_edit_leads_to_the_list_searched_by_its_title(): void
    {
        // Official guides are never edited, and the guides list has no «Ver» action: Filament would
        // point at `?tableAction=view`, which opens the whole list and nothing else (core#982)
        $this->actingAs(UserModel::factory()->admin()->create());
        self::siteGuide('Zzq normas del local', source: 'core');

        $result = $this->only($this->search('Zzq'), KnowledgeGuideResource::class);

        $this->assertSame(KnowledgeGuideResource::getUrl('index', ['search' => 'Zzq normas del local']), $result->url);
    }

    public function test_nobody_finds_what_they_may_not_list(): void
    {
        $this->actingAs($this->editorWithPermissions(['events.view_any']));
        ArticleModel::factory()->create(['title' => 'Crónica del torneo']);

        $this->assertArrayNotHasKey(Str::ucfirst(ArticleResource::getPluralModelLabel()), $this->search('Crónica'));
    }

    public function test_group_titles_start_with_a_capital_letter(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        AdminPanel::get()->resources([LowercaseLabelFixtureResource::class]);
        TagModel::factory()->create(['name' => 'Zzq escaramuzas']);

        $results = $this->search('Zzq');

        $this->assertArrayHasKey('Cosas de prueba', $results);
        $this->assertArrayNotHasKey('cosas de prueba', $results);
        $this->assertSame(LowercaseLabelFixtureResource::RESULT_URL, $results['Cosas de prueba'][0]->url);
    }

    /**
     * @return array<string, list<GlobalSearchResult>>
     */
    private function search(string $query): array
    {
        $provider = AdminPanel::get()->getGlobalSearchProvider();
        $this->assertNotNull($provider);
        $results = $provider->getResults($query);
        $this->assertNotNull($results);

        $groups = [];

        foreach ($results->getCategories() as $group => $groupResults) {
            $groups[(string) $group] = array_values(array_filter(
                $groupResults instanceof Collection ? $groupResults->all() : (array) $groupResults,
                static fn (mixed $result): bool => $result instanceof GlobalSearchResult,
            ));
        }

        return $groups;
    }

    /**
     * @param  array<string, list<GlobalSearchResult>>  $results
     * @param  class-string<FilamentResource>  $resource
     * @return list<string>
     */
    private function titles(array $results, string $resource): array
    {
        return array_map(
            static fn (GlobalSearchResult $result): string => $result->title instanceof Htmlable ? $result->title->toHtml() : $result->title,
            $results[Str::ucfirst($resource::getPluralModelLabel())] ?? [],
        );
    }

    /**
     * @param  array<string, list<GlobalSearchResult>>  $results
     * @param  class-string<FilamentResource>  $resource
     */
    private function only(array $results, string $resource): GlobalSearchResult
    {
        $group = $results[Str::ucfirst($resource::getPluralModelLabel())] ?? [];
        $this->assertCount(1, $group);

        return $group[0];
    }

    private static function siteGuide(string $title, string $source = 'site'): KnowledgeGuideModel
    {
        return KnowledgeGuideModel::query()->create([
            'guide_id' => $source === 'site' ? 'site.normas-'.Str::random(6) : 'core.site.example-'.Str::random(6),
            'locale' => KnowledgeGuideResource::locale(),
            'source' => $source,
            'module' => null,
            'audience' => 'site',
            'category_id' => 'community',
            'sort_order' => 10,
            'title' => $title,
            'summary' => 'Resumen',
            'keywords' => [],
            'body_format' => 'html',
            'body' => '<p>Cuerpo.</p>',
            'body_text' => 'Cuerpo.',
            'conditions' => [],
            'related' => [],
            'featured' => false,
            'content_hash' => str_repeat('b', 40),
            'active' => true,
        ]);
    }
}
