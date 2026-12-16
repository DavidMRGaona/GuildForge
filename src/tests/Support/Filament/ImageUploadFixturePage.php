<?php

declare(strict_types=1);

namespace Tests\Support\Filament;

use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Pages\Page;
use Filament\Schemas\Schema;

/**
 * An image field as a module writes it, with Filament's own `image()` and nothing else (core#968):
 * the core must still refuse the formats it cannot clean.
 *
 * @property Schema $form
 */
final class ImageUploadFixturePage extends Page implements HasForms
{
    use InteractsWithForms;

    protected string $view = 'filament.pages.simple-settings';

    protected static bool $shouldRegisterNavigation = false;

    /**
     * @var array<string, mixed>
     */
    public ?array $data = [];

    /**
     * @var array<string, mixed>|null
     */
    public ?array $saved = null;

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                FileUpload::make('photo')->label('Foto')->image()->disk('images')->directory('fixtures'),
                // A module's own list (link-page's QR logos take SVG)
                FileUpload::make('logo')->label('Logo')->image()->acceptedFileTypes(['image/png', 'image/svg+xml'])->disk('images')->directory('fixtures'),
                FileUpload::make('document')->label('Documento')->disk('images')->directory('fixtures'),
            ])
            ->statePath('data');
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            Action::make('save')->label('Guardar cambios')->submit('save'),
        ];
    }

    public function save(): void
    {
        $this->saved = $this->form->getState();
    }
}
