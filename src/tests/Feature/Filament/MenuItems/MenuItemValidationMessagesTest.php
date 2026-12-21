<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\MenuItems;

use App\Filament\Resources\MenuItemResource\Pages\CreateMenuItem;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

final class MenuItemValidationMessagesTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_errors_name_each_field_as_its_label_reads_in_a_sentence(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        $errors = Livewire::test(CreateMenuItem::class)
            ->fillForm([
                'location' => 'header',
                'label' => '',
                'url' => 'no es una dirección',
                'target' => '_self',
                'visibility' => 'public',
                'sort_order' => 1,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['label' => 'required', 'url' => 'url'])
            ->errors();

        $this->assertSame('El campo URL externa debe ser una URL válida.', $errors->first('data.url'));
        $this->assertSame('El campo etiqueta es obligatorio.', $errors->first('data.label'));
    }
}
