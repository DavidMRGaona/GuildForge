<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\KnowledgeBasePage;
use App\Filament\Resources\HeroSlideResource;
use App\Filament\Support\PanelNavigationGroup;
use App\Filament\Support\PlainLabel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\HtmlString;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\Filament\AdminPanel;
use Tests\Support\Filament\Navigation\AdminOnlyFixturePage;
use Tests\Support\Filament\Navigation\ChildEntryFixturePage;
use Tests\TestCase;

/**
 * The panel sidebar: entries grouped by task in the core's groups (core#409).
 */
final class PanelNavigationTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use LazilyRefreshDatabase;

    public function test_a_legacy_string_group_with_a_core_label_merges_into_it(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        Filament::setCurrentPanel('admin');
        $panel = AdminPanel::get();
        $panel->navigationItems([NavigationItem::make('Legacy item')->group('Contenido')->url('/legacy')->sort(50)]);

        $content = array_values(array_filter(
            $panel->getNavigation(),
            static fn (NavigationGroup $group): bool => $group->getLabel() === 'Contenido',
        ));

        $this->assertCount(1, $content);
        $labels = collect($content[0]->getItems())->map(static fn (NavigationItem $item): string => PlainLabel::of($item->getLabel()))->all();
        $this->assertContains('Legacy item', $labels);
        $this->assertContains('Eventos', $labels);
    }

    public function test_a_group_nobody_registered_goes_after_the_core_groups(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        Filament::setCurrentPanel('admin');
        $panel = AdminPanel::get();
        $panel->navigationItems([NavigationItem::make('Unregistered item')->group('Unregistered group')->url('/unregistered')]);

        $labels = array_values(array_filter(array_map(
            static fn (NavigationGroup $group): string => PlainLabel::of($group->getLabel()),
            $panel->getNavigation(),
        )));

        $this->assertSame('Unregistered group', end($labels));
        $this->assertSame('Contenido', $labels[0]);
    }

    public function test_the_panel_registers_only_the_core_groups(): void
    {
        $this->assertSame(
            ['Contenido', 'Actividades', 'Comunicación', 'Personas', 'Asociación', 'Sitio web', 'Catálogos', 'Sistema'],
            array_keys(AdminPanel::get()->getNavigationGroups()),
        );
    }

    /**
     * Module entries for the association's own records (members, inventory) name the group with its label (core#928).
     */
    public function test_an_entry_naming_the_association_group_sits_between_people_and_the_website(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        Filament::setCurrentPanel('admin');
        $panel = AdminPanel::get();
        $panel->navigationItems([
            NavigationItem::make('Association item')->group(PanelNavigationGroup::Association->getLabel())->url('/association'),
        ]);

        $tree = [];
        foreach ($panel->getNavigation() as $group) {
            $tree[PlainLabel::of($group->getLabel())] = collect($group->getItems())
                ->map(static fn (NavigationItem $item): string => PlainLabel::of($item->getLabel()))
                ->values()
                ->all();
        }

        $this->assertSame(['Association item'], $tree['Asociación']);
        $labels = array_keys($tree);
        $this->assertSame(array_search('Personas', $labels, true) + 1, array_search('Asociación', $labels, true));
        $this->assertSame(array_search('Asociación', $labels, true) + 1, array_search('Sitio web', $labels, true));
    }

    public function test_admin_sees_the_core_entries_grouped_by_task(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        Filament::setCurrentPanel('admin');

        $tree = [];
        foreach (AdminPanel::get()->getNavigation() as $group) {
            $tree[PlainLabel::of($group->getLabel())] = collect($group->getItems())
                ->map(static fn (NavigationItem $item): string => PlainLabel::of($item->getLabel()))
                ->values()
                ->all();
        }

        $this->assertSame([
            '' => ['Escritorio'],
            'Contenido' => ['Eventos', 'Artículos', 'Galerías', 'Biblioteca de medios', 'Guías de ayuda'],
            'Comunicación' => ['Mensajes denunciados'],
            'Personas' => ['Usuarios', 'Roles', 'Bots', 'Datos personales'],
            'Sitio web' => ['Hero slides', 'Navegación', 'Pie de página', 'Nosotros', 'Páginas legales'],
            'Catálogos' => ['Etiquetas'],
            'Sistema' => ['Configuración', 'Módulos', 'Actualizaciones de módulos', 'Actualización del core', 'Errores'],
        ], $tree);
    }

    public function test_an_editor_sees_only_groups_with_entries_they_may_open(): void
    {
        $this->actingAs($this->editorWithPermissions(['events.view_any', 'hero_slides.view_any']));
        Filament::setCurrentPanel('admin');

        $labels = array_values(array_filter(array_map(
            static fn (NavigationGroup $group): string => PlainLabel::of($group->getLabel()),
            AdminPanel::get()->getNavigation(),
        )));

        $this->assertSame(['Contenido', 'Sitio web'], $labels);
    }

    /**
     * Whoever may open campaigns but not tables: Filament drops the entry with its parent (game-tables#439)
     */
    public function test_an_entry_whose_parent_the_viewer_does_not_see_stands_on_its_own(): void
    {
        $this->assertSame(['First', 'Campaigns', 'Last'], $this->activities([
            NavigationItem::make('Last')->url('/last')->sort(30),
            NavigationItem::make('Tables')->url('/tables')->sort(5)->hidden(),
            NavigationItem::make('Campaigns')->parentItem('Tables')->url('/campaigns')->sort(20),
            NavigationItem::make('First')->url('/first')->sort(10),
        ]));
    }

    public function test_an_entry_whose_parent_is_not_registered_stands_on_its_own(): void
    {
        $this->assertSame(['Campaigns', 'Genres'], $this->activities([
            NavigationItem::make('Campaigns')->parentItem('Tables')->url('/campaigns')->sort(10),
            NavigationItem::make('Genres')->parentItem('Tables')->url('/genres')->sort(20),
        ]));
    }

    public function test_an_entry_whose_parent_is_in_another_group_stands_on_its_own(): void
    {
        $this->assertSame(['Campaigns'], $this->activities([
            NavigationItem::make('Campaigns')->parentItem('Eventos')->url('/campaigns'),
        ]));
    }

    /**
     * Filament finds the parent by its key or by its label
     */
    #[TestWith(['Tables'])]
    #[TestWith(['tables-key'])]
    #[TestWith(['<b>Tables</b>', true])]
    public function test_an_entry_stays_under_the_parent_the_viewer_sees(string $parent, bool $htmlLabel = false): void
    {
        $this->assertSame(['Tables' => ['Campaigns', 'Genres']], $this->activities([
            NavigationItem::make($htmlLabel ? new HtmlString('<b>Tables</b>') : 'Tables')
                ->key('tables-key')->icon('heroicon-o-star')->url('/tables'),
            NavigationItem::make('Genres')->parentItem($parent)->url('/genres')->sort(20),
            NavigationItem::make('Campaigns')->parentItem($parent)->url('/campaigns')->sort(10),
        ]));
    }

    public function test_an_entry_the_viewer_may_not_open_does_not_show_without_its_parent_either(): void
    {
        $this->assertSame(['Genres'], $this->activities([
            NavigationItem::make('Campaigns')->parentItem('Tables')->url('/campaigns')->visible(false),
            NavigationItem::make('Genres')->parentItem('Tables')->url('/genres'),
        ]));
    }

    public function test_entries_hanging_from_a_child_entry_are_not_lost(): void
    {
        $this->assertSame(['Tables' => ['Campaigns'], 'Sessions'], $this->activities([
            NavigationItem::make('Tables')->icon('heroicon-o-star')->url('/tables')->sort(10),
            NavigationItem::make('Campaigns')->parentItem('Tables')->url('/campaigns')->sort(20),
            NavigationItem::make('Sessions')->parentItem('Campaigns')->url('/sessions')->sort(30),
        ]));
    }

    /**
     * As module pages do it: each says whether it opens, and the second always names the first
     */
    public function test_a_page_shows_in_the_menu_when_the_page_it_hangs_from_is_closed_to_the_viewer(): void
    {
        $this->actingAs($this->editorWithPermissions(['events.view_any']));
        Filament::setCurrentPanel('admin');
        AdminPanel::get()->pages([AdminOnlyFixturePage::class, ChildEntryFixturePage::class]);

        $this->assertSame(
            [ChildEntryFixturePage::getNavigationLabel()],
            $this->tree(AdminPanel::get()->getNavigation())[PanelNavigationGroup::Activities->getLabel()] ?? null,
        );
    }

    /**
     * «Hero slides» and «slide» are the accepted names for the home page carousel; they stay as they are.
     */
    public function test_home_page_slides_keep_their_accepted_names(): void
    {
        $this->assertSame('Hero slides', HeroSlideResource::getNavigationLabel());
        $this->assertSame('slide', HeroSlideResource::getModelLabel());
        $this->assertSame('Hero slides', HeroSlideResource::getPluralModelLabel());
        $this->assertSame('Crear slide', __('authorization.permissions.hero_slides.create'));
        $this->assertSame('Ver listado de slides', __('authorization.permissions.hero_slides.view_any'));
    }

    public function test_help_is_not_in_the_sidebar(): void
    {
        $this->assertFalse(KnowledgeBasePage::shouldRegisterNavigation());
    }

    /**
     * What an administrator sees in the activities group with these entries
     *
     * @param  list<NavigationItem>  $items
     * @return array<int|string, string|list<string>>
     */
    private function activities(array $items): array
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        Filament::setCurrentPanel('admin');
        $group = PanelNavigationGroup::Activities->getLabel();
        AdminPanel::get()->navigationItems(array_map(
            static fn (NavigationItem $item): NavigationItem => $item->group($group),
            $items,
        ));

        return $this->tree(AdminPanel::get()->getNavigation())[$group] ?? [];
    }

    /**
     * Entries by group; one with others under it is the key of their labels
     *
     * @param  array<NavigationGroup>  $navigation
     * @return array<string, array<int|string, string|list<string>>>
     */
    private function tree(array $navigation): array
    {
        $tree = [];

        foreach ($navigation as $group) {
            $entries = [];

            foreach ($this->entries($group->getItems()) as $item) {
                $label = strip_tags(PlainLabel::of($item->getLabel()));
                $children = array_map(
                    static fn (NavigationItem $child): string => PlainLabel::of($child->getLabel()),
                    $this->entries($item->getChildItems()),
                );

                if ($children === []) {
                    $entries[] = $label;
                } else {
                    $entries[$label] = $children;
                }
            }

            $tree[PlainLabel::of($group->getLabel())] = $entries;
        }

        return $tree;
    }

    /**
     * @param  array<NavigationItem>|Arrayable<array-key, NavigationItem>  $items
     * @return list<NavigationItem>
     */
    private function entries(array|Arrayable $items): array
    {
        return array_values($items instanceof Arrayable ? $items->toArray() : $items);
    }
}
