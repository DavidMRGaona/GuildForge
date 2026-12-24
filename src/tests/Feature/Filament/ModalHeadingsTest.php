<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\EventResource\Pages\EditEvent;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\Action;
use Filament\Actions\AssociateAction;
use Filament\Actions\AttachAction;
use Filament\Actions\BulkAction;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\DetachBulkAction;
use Filament\Actions\DissociateBulkAction;
use Filament\Actions\ExportAction;
use Filament\Actions\ExportBulkAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\ImportAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Filament\ModalCreateFixtureResource\Pages\ListModalCreateThings;
use Tests\Support\Filament\ModalCreateRelationManagerFixture;
use Tests\TestCase;

/**
 * Modal headings name the record in sentence case («Crear tipo de documento»), whatever the action
 * and wherever it sits (core#1237); one written by hand stays as it is.
 */
final class ModalHeadingsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_a_resource_that_creates_in_a_modal_keeps_its_label_in_sentence_case(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(ListModalCreateThings::class)
            ->mountAction('create')
            ->assertMountedActionModalSee('Crear tipo de documento');
    }

    public function test_a_related_table_that_creates_in_a_modal_keeps_its_label_in_sentence_case(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(ModalCreateRelationManagerFixture::class, $this->relatedTable())
            ->mountAction(TestAction::make('create')->table())
            ->assertMountedActionModalSee('Crear tipo de documento');
    }

    public function test_a_heading_written_by_hand_is_left_alone(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(ListModalCreateThings::class)
            ->mountAction('createWithOwnHeading')
            ->assertMountedActionModalSee('Alta en el Registro Mercantil');

        Livewire::test(ModalCreateRelationManagerFixture::class, $this->relatedTable())
            ->mountAction(TestAction::make('createWithOwnHeading')->table())
            ->assertMountedActionModalSee('Alta en el Registro Mercantil');
    }

    /**
     * @param  class-string<Action|BulkAction>  $action
     */
    #[DataProvider('headings')]
    public function test_every_action_that_names_the_kind_of_record_uses_sentence_case(string $action, string $heading): void
    {
        $this->assertSame($heading, $action::make()
            ->modelLabel('Tipo de documento')
            ->pluralModelLabel('Tipos de documento')
            ->getModalHeading());
    }

    /**
     * @return iterable<string, array{class-string<Action|BulkAction>, string}>
     */
    public static function headings(): iterable
    {
        yield 'create' => [CreateAction::class, 'Crear tipo de documento'];
        yield 'associate' => [AssociateAction::class, 'Asociar tipo de documento'];
        yield 'attach' => [AttachAction::class, 'Vincular tipo de documento'];
        yield 'import' => [ImportAction::class, 'Importar tipos de documento'];
        yield 'export' => [ExportAction::class, 'Exportar tipos de documento'];
        yield 'export selected' => [ExportBulkAction::class, 'Exportar tipos de documento'];
        yield 'delete selected' => [DeleteBulkAction::class, 'Borrar tipos de documento seleccionados'];
        yield 'force delete selected' => [ForceDeleteBulkAction::class, 'Forzar la eliminación de los tipos de documento seleccionados'];
        yield 'restore selected' => [RestoreBulkAction::class, 'Restaurar los tipos de documento seleccionados'];
        yield 'detach selected' => [DetachBulkAction::class, 'Desvincular tipos de documento seleccionados'];
        yield 'dissociate selected' => [DissociateBulkAction::class, 'Disociar tipos de documento seleccionados'];
    }

    /**
     * @return array{ownerRecord: EventModel, pageClass: class-string<EditEvent>}
     */
    private function relatedTable(): array
    {
        return ['ownerRecord' => EventModel::factory()->create(), 'pageClass' => EditEvent::class];
    }
}
