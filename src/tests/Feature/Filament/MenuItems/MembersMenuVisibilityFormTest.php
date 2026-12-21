<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\MenuItems;

use App\Domain\Navigation\Enums\MenuVisibility;
use App\Filament\Resources\MenuItemResource\Pages\CreateMenuItem;
use App\Filament\Resources\MenuItemResource\Pages\ListMenuItems;
use App\Infrastructure\Navigation\Persistence\Eloquent\Models\MenuItemModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Links for association members only (core#1016), chosen in the panel's menu form.
 */
final class MembersMenuVisibilityFormTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(UserModel::factory()->admin()->create());
    }

    public function test_the_form_offers_and_saves_the_members_visibility(): void
    {
        Livewire::test(CreateMenuItem::class)
            ->assertFormFieldExists('visibility', fn ($field): bool => $field->getOptions() === [
                'public' => 'Público',
                'authenticated' => 'Solo autenticados',
                'guests' => 'Solo invitados',
                'members' => 'Solo socios',
                'permission' => 'Por permiso',
            ])
            ->fillForm([
                'location' => 'header',
                'label' => 'Transparencia',
                'url' => 'https://ejemplo.org/transparencia',
                'target' => '_self',
                'visibility' => 'members',
                'sort_order' => 1,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(MenuVisibility::Members, MenuItemModel::query()->where('label', 'Transparencia')->firstOrFail()->visibility);
    }

    public function test_a_visibility_the_form_does_not_offer_is_refused(): void
    {
        // Filament checks a single select against its options
        Livewire::test(CreateMenuItem::class)
            ->fillForm([
                'location' => 'header',
                'label' => 'Forjado',
                'url' => 'https://ejemplo.org/forjado',
                'target' => '_self',
                'visibility' => 'staff',
                'sort_order' => 1,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['visibility']);

        $this->assertFalse(MenuItemModel::query()->where('label', 'Forjado')->exists());
    }

    public function test_the_list_shows_and_filters_members_links(): void
    {
        $members = MenuItemModel::factory()->create(['label' => 'Transparencia', 'visibility' => MenuVisibility::Members]);
        $public = MenuItemModel::factory()->create(['label' => 'Inicio', 'visibility' => MenuVisibility::Public]);

        Livewire::test(ListMenuItems::class)
            ->assertSee('Solo socios')
            ->filterTable('visibility', MenuVisibility::Members->value)
            ->assertCanSeeTableRecords([$members])
            ->assertCanNotSeeTableRecords([$public]);
    }
}
