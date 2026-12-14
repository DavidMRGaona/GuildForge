<?php

declare(strict_types=1);

namespace Tests\Support\Filament;

use App\Http\Middleware\AllowCameraOnThisPage;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Pages\Page;
use Filament\Schemas\Schema;

/**
 * Stands in for a module's panel page that opens the camera (a barcode scanner): it declares it
 * through Filament's route middleware and nothing else.
 *
 * @property Schema $form
 */
final class CameraFixturePage extends Page implements HasForms
{
    use InteractsWithForms;

    protected string $view = 'filament.pages.simple-settings';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'camera-fixture';

    /**
     * @var string|array<string>
     */
    protected static string|array $routeMiddleware = [AllowCameraOnThisPage::class];

    /**
     * @var array<string, mixed>
     */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill(['code' => '']);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('code')->label('Código'),
            ])
            ->statePath('data');
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [];
    }

    public function save(): void {}
}
