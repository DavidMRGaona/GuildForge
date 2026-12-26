<?php

declare(strict_types=1);

namespace App\Filament\Actions;

use App\Application\AccountDeletion\DTOs\AccountDeactivationDTO;
use App\Application\AccountDeletion\Services\AccountDeactivationInterface;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Support\DecisionReasonFields;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/**
 * «Desactivar», the same from the users table and from the user page. Whoever does it says first whether its
 * owner is told (core#1317), with nothing chosen beforehand: an account is also deactivated because its owner
 * asked for it. Told, they get the reason by mail, since they cannot sign in any more.
 */
final class DeactivateAccountAction
{
    public const string NAME = 'deactivate';

    public const string TELL = 'tell';

    public const string SILENT = 'silent';

    /**
     * @param  Closure(): UserModel|null  $recordResolver  on a page; a table gives each row's account itself
     */
    public static function make(?Closure $recordResolver = null): Action
    {
        $action = Action::make(self::NAME)
            ->authorize('delete')
            ->label(__('filament.users.actions.deactivate'))
            ->icon('heroicon-o-no-symbol')
            ->color('warning')
            ->visible(static fn (UserModel $record, Component $livewire): bool => $record->id !== Auth::id()
                && (! $record->trashed() || self::isOpenFor($record, $livewire)))
            ->modalHeading(__('filament.users.actions.deactivate'))
            ->modalDescription(static fn (): string => UserResource::deactivateConfirmation())
            ->modalIcon('heroicon-o-no-symbol')
            ->modalIconColor('warning')
            ->modalSubmitActionLabel(__('filament.users.actions.deactivate'))
            // An anonymized account has nobody to tell
            ->schema(static fn (UserModel $record): array => $record->anonymized_at === null ? self::fields() : [])
            ->action(static function (UserModel $record, array $data, Component $livewire): void {
                if ($record->id === Auth::id()) {
                    Notification::make()->title(__('filament.users.actions.cannotDeactivateSelf'))->danger()->send();

                    return;
                }

                $reason = ($data['notice'] ?? null) === self::TELL ? (string) ($data['reason'] ?? '') : null;
                self::report(app(AccountDeactivationInterface::class)->deactivate((string) Auth::id(), (string) $record->id, $reason), $reason !== null);

                if ($livewire instanceof EditUser) {
                    $livewire->redirect(UserResource::getUrl('index'));
                }
            });

        return $recordResolver instanceof Closure ? $action->record($recordResolver) : $action;
    }

    /**
     * Whether its dialog is open for that account. Filament drops without a word the confirmation of an action
     * that no longer shows: one deactivated meanwhile has to reach the service, which says so.
     */
    private static function isOpenFor(UserModel $record, Component $livewire): bool
    {
        $mounted = Arr::last((array) data_get($livewire, 'mountedActions'));

        return is_array($mounted)
            && ($mounted['name'] ?? null) === self::NAME
            // A page has no key in the context: its account is the only one
            && data_get($mounted, 'context.recordKey', $record->id) === $record->id;
    }

    /**
     * @return array{Radio, Group}
     */
    private static function fields(): array
    {
        return [
            Radio::make('notice')
                ->label(__('filament.users.actions.deactivateModal.notice'))
                ->options([
                    self::TELL => __('filament.users.actions.deactivateModal.tell'),
                    self::SILENT => __('filament.users.actions.deactivateModal.silent'),
                ])
                ->descriptions([
                    self::TELL => __('filament.users.actions.deactivateModal.tellWhen'),
                    self::SILENT => __('filament.users.actions.deactivateModal.silentWhen'),
                ])
                ->required()
                ->live(),
            Group::make(DecisionReasonFields::make('account', __('filament.users.actions.deactivateModal.reasonHelp')))
                ->visible(static fn (Get $get): bool => $get('notice') === self::TELL),
        ];
    }

    private static function report(AccountDeactivationDTO $result, bool $told): void
    {
        $notification = match (true) {
            ! $result->deactivated => Notification::make()
                ->title(__('filament.users.actions.deactivateModal.already'))
                ->body(__('filament.users.actions.deactivateModal.alreadyBody'))
                ->info(),
            $result->mailFailed => Notification::make()
                ->title(__('filament.users.actions.deactivateModal.notTold'))
                ->body(__('filament.users.actions.deactivateModal.notToldBody'))
                ->warning()
                ->persistent(),
            default => Notification::make()
                ->title(__('filament.users.actions.deactivated'))
                ->body($told ? (string) __('filament.users.actions.deactivateModal.told') : null)
                ->success(),
        };

        $notification->send();
    }
}
