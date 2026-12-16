<?php

declare(strict_types=1);

namespace Tests\Support\Analytics\ExampleModule\Filament\Pages;

use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Schema;

/**
 * A module's panel page for the panel's automatic usage events (core#943): one action that runs,
 * one that halts, one whose form fails validation, and a form with a repeater whose own actions
 * (add, delete) are a form's, not the page's, next to actions the page places in the form (a
 * field's suffix action, `Actions::make()`), which are the page's.
 *
 * @property-read Schema $form
 */
final class ExampleToolsPage extends Page
{
    public int $archived = 0;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill(['items' => [['label' => 'Uno'], ['label' => 'Dos']]]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Repeater::make('items')->schema([TextInput::make('label')]),
                // Placed by the page: they count
                TextInput::make('host')->suffixAction(Action::make('lookupHost')->action(fn () => $this->archived++)),
                Actions::make([Action::make('sendTest')->action(fn () => $this->archived++)])->key('tools'),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedSchema::make('form')]);
    }

    protected string $view = 'filament-panels::pages.page';

    protected static ?string $slug = 'example-tools';

    /**
     * @return list<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('archiveAll')->action(function (): void {
                $this->archived++;
            }),
            Action::make('stopHere')->action(static function (Action $action): void {
                $action->halt();
            }),
            Action::make('askFirst')
                ->schema([TextInput::make('reason')->required()])
                ->action(function (): void {
                    $this->archived++;
                }),
        ];
    }
}
