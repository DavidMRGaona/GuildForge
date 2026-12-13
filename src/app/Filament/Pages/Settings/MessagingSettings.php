<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Domain\Messaging\Enums\MessagingOpenTo;
use App\Filament\Clusters\SettingsCluster;
use App\Filament\Concerns\ChecksPermissions;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;

/**
 * «Mensajes privados» (core#902): who may open free conversations on the site. Conversations of
 * modules always work. Nothing of any conversation is ever shown in the panel.
 *
 * @property Schema $form
 */
final class MessagingSettings extends Page implements HasForms
{
    use ChecksPermissions;
    use InteractsWithForms;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-envelope';

    protected static ?string $cluster = SettingsCluster::class;

    protected static ?int $navigationSort = 60;

    protected static ?string $slug = 'mensajes-privados';

    protected string $view = 'filament.pages.settings.messaging-settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function getNavigationLabel(): string
    {
        return __('filament.messaging_settings.navigation');
    }

    public function getTitle(): string
    {
        return __('filament.messaging_settings.title');
    }

    public static function canAccess(): bool
    {
        return self::userCan('settings.manage');
    }

    public function mount(MessagingSettingsServiceInterface $settings): void
    {
        $this->form->fill(['open_to' => $settings->openTo()->value]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Radio::make('open_to')
                    ->label(__('filament.messaging_settings.open_to'))
                    ->helperText(__('filament.messaging_settings.open_to_help'))
                    ->options($this->options())
                    ->in(array_keys($this->options()))
                    ->required(),
            ])
            ->statePath('data');
    }

    public function save(MessagingSettingsServiceInterface $settings): void
    {
        abort_unless(self::canAccess(), 403);

        $data = $this->form->getState();
        $settings->save(MessagingOpenTo::fromStored($data['open_to'] ?? null));

        Notification::make()
            ->title(__('filament.messaging_settings.saved'))
            ->success()
            ->send();
    }

    /**
     * @return list<Action>
     */
    protected function getFormActions(): array
    {
        return [
            Action::make('save')
                ->label(__('common.save'))
                ->submit('save'),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function options(): array
    {
        $options = [];
        foreach (MessagingOpenTo::cases() as $case) {
            $options[$case->value] = __('filament.messaging_settings.options.'.$case->value);
        }

        return $options;
    }
}
