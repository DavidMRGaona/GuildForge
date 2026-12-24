<?php

declare(strict_types=1);

namespace App\Filament\Actions;

use App\Application\AccountDeletion\Services\DeactivatedAccountsInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Profiles\PublicName;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use DateTimeImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * «Conservar» (core#1265), on an account the administration deactivated: its period starts again, so it is
 * not anonymized until it is over, and it stays deactivated.
 *
 * Authorized by UserPolicy::keepDeactivated() (like restoring it), which Filament checks both to show it and
 * again when it runs. It only shows for an account that has a day to be anonymized, and never while
 * impersonating, when the service refuses it too.
 */
final class KeepDeactivatedAccountAction
{
    public const string NAME = 'keepDeactivated';

    /**
     * @param  Closure  $hasADay  whether the account has a day to be anonymized; Filament injects what it asks for
     * @param  (Closure(): UserModel)|null  $recordResolver  where the account comes from when it is not a row action
     */
    public static function make(Closure $hasADay, ?Closure $recordResolver = null): Action
    {
        $action = Action::make(self::NAME);

        if ($recordResolver instanceof Closure) {
            $action->record($recordResolver);
        }

        return $action
            ->authorize('keepDeactivated')
            ->label(__('filament.users.actions.keepDeactivated.label'))
            ->icon('heroicon-o-archive-box')
            ->color('gray')
            ->visible($hasADay)
            ->hidden(static fn (): bool => app(ImpersonationContextInterface::class)->isActive())
            ->requiresConfirmation()
            ->modalHeading(static fn (UserModel $record): string => __('filament.users.actions.keepDeactivated.heading', ['name' => PublicName::orAccountName($record->display_name, $record->name)]))
            ->modalDescription(static fn (): string => __('filament.users.actions.keepDeactivated.description', ['date' => self::untilFromNow()]))
            ->modalIcon('heroicon-o-archive-box')
            ->modalSubmitActionLabel(__('filament.users.actions.keepDeactivated.confirm'))
            ->action(static function (UserModel $record): void {
                $userId = (string) $record->getKey();

                if (! app(DeactivatedAccountsInterface::class)->keep($userId)) {
                    Notification::make()
                        ->title(__('filament.users.actions.keepDeactivated.refused'))
                        ->body(__('filament.users.actions.keepDeactivated.refusedBody'))
                        ->danger()
                        ->send();

                    return;
                }

                Log::info('Deactivated account kept from the panel', ['actor_id' => (string) Auth::id(), 'user_id' => $userId]);

                Notification::make()
                    ->title(__('filament.users.actions.keepDeactivated.done'))
                    ->success()
                    ->send();
            });
    }

    private static function untilFromNow(): string
    {
        $until = app(DeactivatedAccountsInterface::class)->keptUntilFromNow();

        return $until instanceof DateTimeImmutable ? app(TimezoneServiceInterface::class)->format($until, 'd/m/Y') : '';
    }
}
