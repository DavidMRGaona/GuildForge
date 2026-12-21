<?php

declare(strict_types=1);

namespace App\Filament\Resources\UserResource\Pages;

use App\Application\DTOs\AnonymizeUserDTO;
use App\Application\Services\UserServiceInterface;
use App\Domain\Events\UserProfileUpdated;
use App\Domain\PersonalData\Exceptions\PersonalDataErasureFailedException;
use App\Filament\Actions\ImpersonateAction;
use App\Filament\Actions\ResetPublicProfileAction;
use App\Filament\Actions\ResetTwoFactorAction;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Concerns\SavesRolesThroughTheGrantRule;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\VerifyPendingEmailNotification;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

class EditUser extends EditRecord
{
    use HasKnowledgeGuideAction;
    use SavesRolesThroughTheGrantRule;

    protected static string $resource = UserResource::class;

    /**
     * The address is not one of them: it never changes from here (splitEmailChange())
     *
     * @var list<string>
     */
    private const array PROFILE_FIELDS = ['name', 'display_name', 'avatar_public_id'];

    /** Whether the save being handled asked for a new address: the field then shows the current one again */
    private bool $emailChangeRequested = false;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var UserModel $user */
        $user = $this->record;

        // Every role the account holds, inactive ones included
        $data['roles'] = $user->roles()->pluck('roles.name')->all();

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var UserModel $record */
        [$data, $submittedRoles] = $this->splitSubmittedRoles($data);
        [$data, $newEmail] = $this->splitEmailChange($record, $data);
        $actorId = (string) Auth::id();

        $saved = $this->saveAccountWithRoles($record, $submittedRoles, static function () use ($record, $data, $newEmail, $actorId): UserModel {
            $record->update($data);

            // The same event as when the person edits their own profile, once and after the
            // commit; saving only roles, a password or nothing leaves it out
            if ($record->wasChanged(self::PROFILE_FIELDS)) {
                $userId = (string) $record->getKey();
                DB::afterCommit(static function () use ($userId): void {
                    Event::dispatch(new UserProfileUpdated($userId));
                });
            }

            // Only once the change is saved: a refused role change rolls it back and sends nothing
            if ($newEmail !== null) {
                DB::afterCommit(static function () use ($record, $newEmail, $actorId): void {
                    // Logged first: the change is already saved, whatever happens to the mail.
                    // Ids only: the addresses are personal data and stay out of the log
                    Log::info('Account email change requested from the panel', [
                        'actor_id' => $actorId,
                        'user_id' => (string) $record->getKey(),
                    ]);

                    $record->notify(new VerifyPendingEmailNotification($newEmail));
                });
            }

            return $record;
        });

        $this->emailChangeRequested = $newEmail !== null;

        if ($newEmail !== null) {
            Notification::make()
                ->title(__('filament.users.notifications.emailChangeRequested'))
                ->body(__('filament.users.notifications.emailChangeRequestedBody'))
                ->info()
                ->send();
        }

        return $saved;
    }

    protected function afterSave(): void
    {
        // The account keeps its address until the link is followed: the field says so again,
        // with the pending one below it, instead of the address just typed
        if ($this->emailChangeRequested) {
            $this->refreshFormData(['email']);
        }
    }

    /**
     * The address is never written from here: a new one becomes the pending change, and only the
     * link sent to it makes it the account's (AuthService::verifyPendingEmail()), as on the
     * profile page. Until then the account keeps its address and its verification. The current
     * address and the pending one change nothing, so saving other fields never cancels a change
     * the person requested and never sends the link again.
     *
     * @param  array<string, mixed>  $data
     * @return array{array<string, mixed>, string|null} the data to save, and the address to send the link to
     */
    private function splitEmailChange(UserModel $record, array $data): array
    {
        $email = $data['email'] ?? null;
        unset($data['email']);

        if (! is_string($email) || $email === $record->email || $email === $record->pending_email) {
            return [$data, null];
        }

        $data['pending_email'] = $email;

        return [$data, $email];
    }

    /**
     * @return array<Action|ActionGroup>
     */
    protected function getHeaderActions(): array
    {
        /** @var UserModel $record */
        $record = $this->record;

        return [
            ImpersonateAction::make(static fn (): UserModel => $record),
            // Saving the current address keeps a pending change (splitEmailChange()): this is
            // how a wrong one is withdrawn. Its link stops working, since it names that address
            Action::make('cancelPendingEmail')
                ->authorize('update')
                ->label(__('filament.users.actions.cancelPendingEmail'))
                ->icon('heroicon-o-envelope')
                ->color('gray')
                ->visible(fn (): bool => filled($record->pending_email) && ! $record->trashed())
                ->requiresConfirmation()
                ->modalHeading(__('filament.users.actions.cancelPendingEmail'))
                ->modalDescription(fn (): string => (string) __('filament.users.actions.cancelPendingEmailConfirm', ['email' => $record->pending_email]))
                ->action(function () use ($record): void {
                    $record->update(['pending_email' => null]);

                    Log::info('Pending account email change cancelled from the panel', [
                        'actor_id' => (string) Auth::id(),
                        'user_id' => (string) $record->getKey(),
                    ]);

                    $this->refreshFormData(['email']);

                    Notification::make()
                        ->title(__('filament.users.actions.pendingEmailCancelled'))
                        ->success()
                        ->send();
                }),
            ResetPublicProfileAction::make(static fn (): UserModel => $record),
            ResetTwoFactorAction::make(static fn (): UserModel => $record),
            Action::make('deactivate')
                ->authorize('delete')
                ->label(__('filament.users.actions.deactivate'))
                ->icon('heroicon-o-no-symbol')
                ->color('warning')
                ->visible(fn (): bool => ! $record->trashed() && $record->id !== Auth::id())
                ->requiresConfirmation()
                ->modalHeading(__('filament.users.actions.deactivate'))
                ->modalDescription(__('filament.users.actions.deactivateConfirm'))
                ->modalIcon('heroicon-o-no-symbol')
                ->modalIconColor('warning')
                ->action(function () use ($record): void {
                    $record->delete();
                    Notification::make()
                        ->title(__('filament.users.actions.deactivated'))
                        ->success()
                        ->send();
                    $this->redirect(UserResource::getUrl('index'));
                }),
            RestoreAction::make()
                ->label(__('filament.users.actions.restore'))
                ->visible(fn (): bool => $record->trashed() && $record->anonymized_at === null)
                ->modalHeading(__('filament.users.actions.restore'))
                ->modalDescription(__('filament.users.actions.restoreConfirm'))
                ->successNotificationTitle(__('filament.users.actions.restored'))
                ->after(fn (UserModel $record) => UserResource::dropRolesOverLimitAfterRestore($record)),
            Action::make('anonymize')
                ->authorize('delete')
                ->label(__('filament.users.actions.anonymize'))
                ->icon('heroicon-o-eye-slash')
                ->color('danger')
                ->visible(fn (): bool => $record->trashed() && $record->anonymized_at === null && $record->id !== Auth::id())
                ->modalHeading(__('filament.users.actions.anonymizeModal.heading', ['name' => $record->display_name ?? $record->name]))
                ->modalDescription(function () use ($record): string {
                    $userService = app(UserServiceInterface::class);
                    $contentCounts = $userService->countUserContent($record->id);
                    $articlesCount = $contentCounts['articles'];

                    if ($articlesCount === 0) {
                        return __('filament.users.actions.anonymizeModal.noContent');
                    }

                    $contentText = trans_choice('filament.users.actions.anonymizeModal.articlesCount', $articlesCount, ['count' => $articlesCount]);

                    return __('filament.users.actions.anonymizeModal.hasContent', ['content' => $contentText]);
                })
                ->modalIcon('heroicon-o-exclamation-triangle')
                ->modalIconColor('danger')
                ->schema(function () use ($record): array {
                    $userService = app(UserServiceInterface::class);
                    $contentCounts = $userService->countUserContent($record->id);
                    $articlesCount = $contentCounts['articles'];

                    if ($articlesCount === 0) {
                        return [];
                    }

                    return [
                        Radio::make('content_action')
                            ->label(__('filament.users.actions.anonymizeModal.contentActionLabel'))
                            ->options([
                                'transfer' => __('filament.users.actions.anonymizeModal.transfer'),
                                'anonymize' => __('filament.users.actions.anonymizeModal.keepAnonymized'),
                            ])
                            ->default('anonymize')
                            ->required()
                            ->live(),
                        Select::make('transfer_to_user_id')
                            ->label(__('filament.users.actions.anonymizeModal.transferTo'))
                            ->options(fn () => UserModel::query()
                                ->whereNull('deleted_at')
                                ->whereNull('anonymized_at')
                                ->where('id', '!=', $record->id)
                                ->pluck('name', 'id'))
                            ->searchable()
                            ->required()
                            ->visible(fn (Get $get): bool => $get('content_action') === 'transfer'),
                    ];
                })
                ->modalSubmitActionLabel(__('filament.users.actions.anonymizeModal.confirm'))
                ->action(function (array $data) use ($record): void {
                    $userService = app(UserServiceInterface::class);
                    $contentCounts = $userService->countUserContent($record->id);
                    $articlesCount = $contentCounts['articles'];

                    try {
                        if ($articlesCount === 0) {
                            $inactiveModules = $userService->anonymize($record->id);
                        } else {
                            $dto = new AnonymizeUserDTO(
                                userId: $record->id,
                                contentAction: $data['content_action'] ?? 'anonymize',
                                transferToUserId: $data['transfer_to_user_id'] ?? null,
                            );
                            $inactiveModules = $userService->anonymizeWithContentTransfer($dto);
                        }
                    } catch (PersonalDataErasureFailedException $exception) {
                        // Nothing changed: the sources to fix, never anything of the person (core#1055)
                        Notification::make()
                            ->title(__('filament.users.actions.anonymizeFailed', ['sources' => implode(', ', $exception->failedSources)]))
                            ->danger()
                            ->persistent()
                            ->send();

                        return;
                    }

                    if ($inactiveModules === []) {
                        Notification::make()
                            ->title(__('filament.users.actions.anonymized'))
                            ->success()
                            ->send();
                    } else {
                        // Installed but not running: they keep their data until they run again (core#1055)
                        Notification::make()
                            ->title(__('filament.users.actions.anonymizedWithInactiveModules', ['modules' => implode(', ', $inactiveModules)]))
                            ->warning()
                            ->persistent()
                            ->send();
                    }
                    $this->redirect(UserResource::getUrl('index'));
                }),
            ...array_filter([$this->knowledgeGuideAction('core.panel.impersonation')]),
        ];
    }
}
