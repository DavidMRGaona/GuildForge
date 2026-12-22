<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\MenuItems;

use App\Domain\Navigation\Enums\MenuLocation;
use App\Domain\Navigation\Enums\MenuVisibility;
use App\Filament\Actions\RowDetailsAction;
use App\Filament\Resources\MenuItemResource;
use App\Filament\Resources\MenuItemResource\Pages\EditMenuItem;
use App\Filament\Resources\MenuItemResource\Pages\ListMenuItems;
use App\Infrastructure\Navigation\Persistence\Eloquent\Models\MenuItemModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A menu link holding a value this version does not know (core#1035): the panel shows it as such and
 * lets it be put right, never saving it without a valid choice.
 */
final class UnknownMenuValuesPanelTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(UserModel::factory()->admin()->create());
    }

    public function test_the_list_shows_the_link_with_its_unknown_visibility(): void
    {
        $unknown = $this->link(['visibility' => 'staff']);
        $public = MenuItemModel::factory()->create(['label' => 'Inicio']);

        $list = Livewire::test(ListMenuItems::class);
        $list->assertOk()
            ->assertCanSeeTableRecords([$unknown, $public])
            ->assertTableColumnFormattedStateSet('visibility', 'Visibilidad desconocida', $unknown)
            ->assertTableColumnFormattedStateSet('visibility', 'Público', $public)
            ->assertDontSee('Ubicación desconocida');

        $page = $list->instance();
        $this->assertInstanceOf(ListMenuItems::class, $page);
        $details = $page->getTable()->getAction(RowDetailsAction::NAME)?->record($unknown)->getModalContent();
        $this->assertStringContainsString('Visibilidad desconocida', $details instanceof View ? $details->render() : (string) $details?->toHtml());
    }

    public function test_the_form_loads_and_asks_for_a_valid_visibility_before_saving(): void
    {
        $link = $this->link(['visibility' => 'staff']);

        $form = Livewire::test(EditMenuItem::class, ['record' => $link->id])
            ->assertOk()
            ->assertFormSet(['visibility' => null, 'label' => 'Personal'])
            ->assertSee('Visibilidad desconocida')
            ->fillForm(['label' => 'Equipo'])
            ->call('save')
            ->assertHasFormErrors(['visibility' => 'required']);
        $this->assertSame(['staff', 'Personal'], $this->stored($link));

        $form->fillForm(['visibility' => 'staff'])
            ->call('save')
            ->assertHasFormErrors(['visibility']);
        $this->assertSame(['staff', 'Personal'], $this->stored($link));

        $form->fillForm(['visibility' => MenuVisibility::Members->value])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(['members', 'Equipo'], $this->stored($link));
    }

    public function test_a_known_visibility_shows_no_notice_in_the_form(): void
    {
        $link = MenuItemModel::factory()->create(['url' => 'https://ejemplo.org']);

        Livewire::test(EditMenuItem::class, ['record' => $link->id])
            ->assertFormSet(['visibility' => 'public', 'location' => 'header', 'target' => '_self'])
            ->assertDontSee('desconocida');
    }

    public function test_reordering_keeps_the_unknown_visibility(): void
    {
        $link = $this->link(['visibility' => 'staff', 'sort_order' => 1]);
        $other = MenuItemModel::factory()->create(['label' => 'Inicio', 'sort_order' => 2]);

        Livewire::test(ListMenuItems::class)->call('reorderTable', [$other->id, $link->id]);

        $this->assertSame([$other->id, $link->id], MenuItemModel::query()->orderBy('sort_order')->pluck('id')->all());
        $this->assertSame(['staff', 'Personal'], $this->stored($link));
    }

    public function test_links_with_an_unknown_location_have_their_own_tab_and_can_be_moved(): void
    {
        $link = $this->link(['location' => 'sidebar']);
        $header = MenuItemModel::factory()->create(['label' => 'Inicio']);

        Livewire::test(ListMenuItems::class)
            ->assertOk()
            ->assertSee('Ubicación desconocida')
            ->assertCanNotSeeTableRecords([$link])
            ->set('activeTab', 'unknown')
            ->assertCanSeeTableRecords([$link])
            ->assertCanNotSeeTableRecords([$header]);

        $record = MenuItemModel::query()->findOrFail($link->id);
        $this->assertSame(['Ubicación' => 'Ubicación desconocida'], MenuItemResource::getGlobalSearchResultDetails($record));

        Livewire::test(EditMenuItem::class, ['record' => $link->id])
            ->assertOk()
            ->assertSee('Ubicación desconocida')
            ->call('save')
            ->assertHasFormErrors(['location' => 'required'])
            ->fillForm(['location' => MenuLocation::Footer->value])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(MenuLocation::Footer, MenuItemModel::query()->findOrFail($link->id)->location);
    }

    public function test_a_link_with_an_unknown_target_asks_for_a_valid_one(): void
    {
        $link = $this->link(['target' => '_popup']);

        Livewire::test(EditMenuItem::class, ['record' => $link->id])
            ->assertOk()
            ->call('save')
            ->assertHasFormErrors(['target' => 'required']);
    }

    /**
     * @param  array<string, int|string>  $stored  Values written straight to the table
     */
    private function link(array $stored): MenuItemModel
    {
        $item = MenuItemModel::factory()->create(['label' => 'Personal', 'url' => 'https://ejemplo.org/personal']);
        DB::table('menu_items')->where('id', $item->id)->update($stored);

        return $item->refresh();
    }

    /**
     * @return array{string, string}
     */
    private function stored(MenuItemModel $link): array
    {
        $row = DB::table('menu_items')->where('id', $link->id)->first(['visibility', 'label']);

        return [(string) $row?->visibility, (string) $row?->label];
    }
}
