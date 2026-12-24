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
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\Filament\AdminPanel;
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
}
