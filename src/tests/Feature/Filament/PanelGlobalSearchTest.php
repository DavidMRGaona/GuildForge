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
use App\Filament\Support\PanelNavigationGroup;
use App\Infrastructure\Knowledge\Persistence\Eloquent\Models\KnowledgeGuideModel;
use App\Infrastructure\Navigation\Persistence\Eloquent\Models\MenuItemModel;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\HeroSlideModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\Navigation\NavigationItem;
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
use Tests\Support\Filament\GlobalSearch\ForbiddenZoneFixtureResource;
use Tests\Support\Filament\GlobalSearch\LowercaseLabelFixtureResource;
use Tests\Support\Filament\GlobalSearch\ShowcaseZoneFixtureResource;
use Tests\Support\Filament\GlobalSearch\SiteAnnexZoneFixtureResource;
use Tests\Support\Filament\GlobalSearch\SiteZoneFixtureResource;
use Tests\Support\Filament\GlobalSearch\TablesZoneFixtureResource;
use Tests\Support\Filament\GlobalSearch\UnsearchedFixtureResource;
use Tests\Support\Filament\GlobalSearch\WarehouseZoneFixtureResource;
use Tests\Support\Filament\Navigation\AdminOnlyFixturePage;
use Tests\Support\Filament\Navigation\OtherGroupFixturePage;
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

    public function test_two_pages_with_the_same_name_keep_their_results_apart(): void
    {
        // Both in the same menu group: only the entry each one hangs from tells them apart (core#1335)
        $this->assertSame([
            'Zonas de prueba (Almacén)' => ['Zzq zona del almacén'],
            'Zonas de prueba (Escaparate)' => ['Zzq zona del escaparate'],
        ], $this->zonesFound('Zzq', [WarehouseZoneFixtureResource::class, ShowcaseZoneFixtureResource::class]));
    }

    public function test_a_page_with_a_repeated_name_that_hangs_from_no_entry_says_its_menu_group(): void
    {
        $this->assertSame([
            'Zonas de prueba (Almacén)' => ['Zzq zona del almacén'],
            'Zonas de prueba ('.PanelNavigationGroup::Site->getLabel().')' => ['Zzq zona de la web'],
            'Zonas de prueba (Escaparate)' => ['Zzq zona del escaparate'],
        ], $this->zonesFound('Zzq', [
            WarehouseZoneFixtureResource::class,
            SiteZoneFixtureResource::class,
            ShowcaseZoneFixtureResource::class,
        ]));
    }

    public function test_a_repeated_name_says_which_page_it_is_even_when_only_one_finds_something(): void
    {
        $this->assertSame(
            ['Zonas de prueba (Escaparate)' => ['Zzq zona del escaparate']],
            $this->zonesFound('Zzq zona del escaparate', [WarehouseZoneFixtureResource::class, ShowcaseZoneFixtureResource::class]),
        );
    }

    public function test_pages_nothing_tells_apart_share_one_heading_and_lose_no_result(): void
    {
        $this->assertSame([
            'Zonas de prueba ('.PanelNavigationGroup::Site->getLabel().')' => ['Zzq zona de la web', 'Zzq zona aneja de la web'],
            'Zonas de prueba (Almacén)' => ['Zzq zona del almacén'],
        ], $this->zonesFound('Zzq', [
            SiteZoneFixtureResource::class,
            WarehouseZoneFixtureResource::class,
            SiteAnnexZoneFixtureResource::class,
        ]));
    }

    public function test_a_page_the_viewer_may_not_open_is_neither_found_nor_hinted_at(): void
    {
        $this->assertSame(
            ['Zonas de prueba' => ['Zzq zona del almacén']],
            $this->zonesFound('Zzq', [WarehouseZoneFixtureResource::class, ForbiddenZoneFixtureResource::class]),
        );
    }

    public function test_a_heading_names_the_parent_entry_only_to_whoever_sees_it_in_the_menu(): void
    {
        AdminPanel::get()->pages([AdminOnlyFixturePage::class]);
        $resources = [SiteZoneFixtureResource::class, TablesZoneFixtureResource::class];

        $this->assertSame([
            'Zonas de prueba ('.PanelNavigationGroup::Site->getLabel().')',
            'Zonas de prueba (Mesas de prueba)',
        ], array_keys($this->zonesFound('Zzq', $resources)));

        // Closed to them, the menu shows the page on its own in its group, and so does the heading (game-tables#439)
        $this->assertSame([
            'Zonas de prueba ('.PanelNavigationGroup::Site->getLabel().')',
            'Zonas de prueba ('.PanelNavigationGroup::Activities->getLabel().')',
        ], array_keys($this->zonesFound('Zzq', $resources, $this->editorWithPermissions(['tags.view_any']))));
    }

    /**
     * An entry with that name in another group is not the one the page hangs from: the menu shows the
     * page on its own there too
     */
    public function test_a_heading_does_not_name_an_entry_of_another_group(): void
    {
        AdminPanel::get()->navigationItems([
            NavigationItem::make(AdminOnlyFixturePage::getNavigationLabel())->group(PanelNavigationGroup::Site->getLabel())->url('/admin/fixture'),
        ])->pages([OtherGroupFixturePage::class]);

        $this->assertSame([
            'Zonas de prueba ('.PanelNavigationGroup::Site->getLabel().')',
            'Zonas de prueba ('.PanelNavigationGroup::Activities->getLabel().')',
        ], array_keys($this->zonesFound('Zzq', [SiteZoneFixtureResource::class, TablesZoneFixtureResource::class])));
    }

    public function test_groups_follow_the_order_their_pages_ask_for(): void
    {
        ShowcaseZoneFixtureResource::globalSearchSort(-1);

        try {
            $found = $this->zonesFound('Zzq', [WarehouseZoneFixtureResource::class, ShowcaseZoneFixtureResource::class]);
        } finally {
            ShowcaseZoneFixtureResource::globalSearchSort(null);
        }

        $this->assertSame(['Zonas de prueba (Escaparate)', 'Zonas de prueba (Almacén)'], array_keys($found));
    }

    /**
     * What an administrator, or whoever is given, finds with these pages in the panel: titles by
     * group heading, in order. The entries «Almacén» and «Escaparate» are in the menu.
     *
     * @param  list<class-string<FilamentResource>>  $resources
     * @return array<string, list<string>>
     */
    private function zonesFound(string $query, array $resources, ?UserModel $viewer = null): array
    {
        $this->actingAs($viewer ?? UserModel::factory()->admin()->create());
        AdminPanel::get()->resources($resources)->navigationItems(array_map(
            static fn (string $label): NavigationItem => NavigationItem::make($label)
                ->group(PanelNavigationGroup::Association->getLabel())
                ->url('/admin/fixture'),
            ['Almacén', 'Escaparate'],
        ));

        return array_map(
            static fn (array $group): array => array_map(
                static fn (GlobalSearchResult $result): string => $result->title instanceof Htmlable ? $result->title->toHtml() : $result->title,
                $group,
            ),
            $this->search($query),
        );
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
