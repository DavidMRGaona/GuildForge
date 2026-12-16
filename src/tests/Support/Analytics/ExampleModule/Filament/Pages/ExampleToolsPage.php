<?php

declare(strict_types=1);

namespace Tests\Support\Analytics\ExampleModule\Filament\Pages;

use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;

/**
 * A module's panel page for the panel's automatic usage events (core#943): one action that runs,
 * one that halts and one whose form fails validation.
 */
final class ExampleToolsPage extends Page
{
    public int $archived = 0;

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
