<?php

declare(strict_types=1);

namespace App\Filament\Actions;

use App\Application\AccountDeletion\Services\AccountRestorationInterface;
use App\Domain\AccountDeletion\Enums\AccountRestorationOutcome;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\RestoreAction;
use Filament\Notifications\Notification;
use Livewire\Component;

/**
 * «Restaurar», the same from the users table and from the user page (core#1271). Filament's own action, so it
 * is authorized by UserPolicy::restore(), but the account is restored by the service, which locks it and
 * reads it again. The pages add TellsOfAccountsNotRestored for a dialog left open meanwhile.
 */
final class RestoreAccountAction
{
    public const string NAME = 'restore';

    public static function make(): RestoreAction
    {
        return RestoreAction::make(self::NAME)
            ->label(__('filament.users.actions.restore'))
            ->visible(static fn (UserModel $record): bool => $record->trashed() && $record->anonymized_at === null)
            ->modalHeading(__('filament.users.actions.restore'))
            ->modalDescription(static fn (UserModel $record): string => UserResource::restoreConfirmation($record))
            ->successNotificationTitle(__('filament.users.actions.restored'))
            ->using(static function (UserModel $record, RestoreAction $action, Component $livewire): bool {
                $restoration = app(AccountRestorationInterface::class)->restore((string) $record->getKey());

                if (! $restoration->isRestored()) {
                    self::tellNotRestored($restoration->outcome, $livewire);
                    // Closes the dialog; it is not counted as a restored account either
                    $action->cancel();
                }

                // The page goes on with this copy
                $record->refresh();
                self::tellDroppedRoles($restoration->droppedRoles);

                return true;
            });
    }

    public static function tellNotRestored(AccountRestorationOutcome $why, Component $livewire): void
    {
        $notification = Notification::make()
            ->title(__('filament.users.actions.notRestored.'.$why->value.'.title'))
            ->body(__('filament.users.actions.notRestored.'.$why->value.'.body'));

        // It is what was wanted, only that somebody did it before
        $why === AccountRestorationOutcome::AlreadyActive
            ? $notification->info()->send()
            : $notification->danger()->persistent()->send();

        if ($livewire instanceof EditUser) {
            // Read again whole: the form still holds what the account was, erased data included
            $livewire->redirect($why === AccountRestorationOutcome::UnknownAccount
                ? UserResource::getUrl('index')
                : UserResource::getUrl('edit', ['record' => $livewire->getRecord()]));
        }
    }

    /**
     * A restored account comes back without the roles that filled up while it was away (holder limit); the
     * person restoring it is told which ones.
     *
     * @param  list<string>  $roles
     */
    private static function tellDroppedRoles(array $roles): void
    {
        if ($roles === []) {
            return;
        }

        Notification::make()
            ->title(__('filament.users.actions.restoredWithoutRoles', ['roles' => implode(', ', $roles)]))
            ->warning()
            ->persistent()
            ->send();
    }
}
