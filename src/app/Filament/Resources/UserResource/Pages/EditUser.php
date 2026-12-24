<?php

declare(strict_types=1);

namespace App\Filament\Resources\UserResource\Pages;

use App\Application\DTOs\AnonymizeUserDTO;
use App\Application\Services\UserServiceInterface;
use App\Domain\Events\UserPasswordChanged;
use App\Domain\Events\UserProfileUpdated;
use App\Domain\PersonalData\Exceptions\PersonalDataErasureFailedException;
use App\Domain\Profiles\PublicName;
use App\Filament\Actions\ImpersonateAction;
use App\Filament\Actions\KeepDeactivatedAccountAction;
use App\Filament\Actions\ResetPublicProfileAction;
use App\Filament\Actions\ResetTwoFactorAction;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Concerns\LetsGoOfUnsavedPictures;
use App\Filament\Resources\UserResource\Concerns\SavesRolesThroughTheGrantRule;
use App\Filament\Support\AnonymizationNotices;
use App\Infrastructure\Media\Services\ProfilePictureReleaser;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\AccountRowLock;
use App\Infrastructure\Support\Announcement;
use App\Notifications\VerifyPendingEmailNotification;
use DateTimeImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;

class EditUser extends EditRecord
{
    use HasKnowledgeGuideAction;
    use LetsGoOfUnsavedPictures;
    use SavesRolesThroughTheGrantRule;

    protected static string $resource = UserResource::class;

    /**
     * The address is not one of them: it never changes from here (splitEmailChange())
     *
     * @var list<string>
     */
    private const array PROFILE_FIELDS = ['name', 'display_name', 'avatar_public_id'];

    /**
     * The picture the form showed when it was filled, null for none or one that was not found. The browser
     * cannot change it.
     */
    #[Locked]
    public ?string $shownPicture = null;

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

    protected function afterFill(): void
    {
        $this->shownPicture = $this->pictureInForm();
    }

    /**
     * The form sends the picture it was filled with, touched or not. Untouched, it is no change: the account
     * may have got another one since, and writing it back would delete that one (core#1139).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (($data['avatar_public_id'] ?? null) === $this->shownPicture) {
            unset($data['avatar_public_id']);
        }

        return $data;
    }

    /**
     * The page of an anonymized account opens for its history, but there is nothing left to edit.
     */
    public function defaultForm(Schema $schema): Schema
    {
        return parent::defaultForm($schema)->disabled(fn (): bool => $this->isAnonymized());
    }

    /**
     * @return array<Action|ActionGroup>
     */
    protected function getFormActions(): array
    {
        return $this->isAnonymized() ? [$this->getCancelFormAction()] : parent::getFormActions();
    }

    #[Exposed]
    public function save(bool $shouldRedirect = true, bool $shouldSendSavedNotification = true): void
    {
        $this->withoutLeavingPictures(fn () => parent::save($shouldRedirect, $shouldSendSavedNotification));
    }

    /**
     * A form opened before the account was anonymized (core#1099): refused before a chosen picture
     * is stored. handleRecordUpdate() asks again with the row held.
     */
    protected function beforeValidate(): void
    {
        if ($this->isAnonymized()) {
            $this->refuseAnonymized();
        }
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

        $saved = $this->saveAccountWithRoles($record, $submittedRoles, function () use ($record, $data, $newEmail, $actorId): UserModel {
            // Anonymizing takes the same row first: either it waits for this save and erases what it
            // wrote, or it is already done and nothing of the person may be written back (core#1099)
            AccountRowLock::hold((string) $record->getKey());

            $current = UserModel::withTrashed()->whereKey($record->getKey())->first(['id', 'anonymized_at', 'avatar_public_id']);

            if ($current?->anonymized_at !== null) {
                $this->refuseAnonymized();
            }

            $knownPicture = $record->avatar_public_id;
            $record->update($data);

            // The model lets go of the picture it knew: one saved since this request began, while this one
            // was uploading its own, is replaced as well (core#1095)
            if ($record->wasChanged('avatar_public_id') && $current?->avatar_public_id !== $knownPicture) {
                app(ProfilePictureReleaser::class)->release((string) $current?->avatar_public_id);
            }

            // The same event as when the person edits their own profile, once and after the
            // commit; saving only roles, a password or nothing leaves it out
            if ($record->wasChanged(self::PROFILE_FIELDS)) {
                $userId = (string) $record->getKey();
                DB::afterCommit(static function () use ($userId): void {
                    Announcement::aboutUser(new UserProfileUpdated($userId), $userId);
                });
            }

            if ($record->wasChanged('password')) {
                $userId = (string) $record->getKey();
                DB::afterCommit(static function () use ($userId): void {
                    Announcement::aboutUser(new UserPasswordChanged($userId), $userId);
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

    private function isAnonymized(): bool
    {
        return $this->record instanceof UserModel && $this->record->anonymized_at !== null;
    }

    /**
     * @throws Halt always, undoing the save
     */
    private function refuseAnonymized(): never
    {
        Notification::make()
            ->title(__('filament.users.notifications.anonymizedNotSaved'))
            ->body(__('filament.users.notifications.anonymizedNotSavedBody'))
            ->danger()
            ->persistent()
            ->send();

        // The erased data stays neither on the screen nor in the form
        $this->getRecord()->refresh();
        $this->fillForm();

        throw (new Halt)->rollBackDatabaseTransaction();
    }

    /** Until when the data of a deactivated account stays: on its way out (core#1057) or kept (core#1265) */
    public function getSubheading(): ?string
    {
        /** @var UserModel $user */
        $user = $this->record;

        return UserResource::pendingDeletionText(UserResource::pendingDeletionOf($user))
            ?? UserResource::keptUntilText(UserResource::keptUntil($user));
    }

    protected function afterSave(): void
    {
        // The account keeps its address until the link is followed: the field says so again,
        // with the pending one below it, instead of the address just typed
        if ($this->emailChangeRequested) {
            $this->refreshFormData(['email']);
        }

        $this->showSavedPicture();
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
                ->modalDescription(static fn (): string => UserResource::deactivateConfirmation())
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
            KeepDeactivatedAccountAction::make(static fn (): bool => UserResource::keptUntil($record) instanceof DateTimeImmutable, static fn (): UserModel => $record),
            RestoreAction::make()
                ->label(__('filament.users.actions.restore'))
                ->visible(fn (): bool => $record->trashed() && $record->anonymized_at === null)
                ->modalHeading(__('filament.users.actions.restore'))
                ->modalDescription(static fn (UserModel $record): string => UserResource::restoreConfirmation($record))
                ->successNotificationTitle(__('filament.users.actions.restored'))
                ->after(fn (UserModel $record) => UserResource::dropRolesOverLimitAfterRestore($record)),
            Action::make('anonymize')
                ->authorize('delete')
                ->label(__('filament.users.actions.anonymize'))
                ->icon('heroicon-o-eye-slash')
                ->color('danger')
                ->visible(fn (): bool => $record->trashed() && $record->anonymized_at === null && $record->id !== Auth::id())
                ->modalHeading(__('filament.users.actions.anonymizeModal.heading', ['name' => PublicName::orAccountName($record->display_name, $record->name)]))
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
                        return AnonymizationNotices::beforeConfirming();
                    }

                    return [
                        ...AnonymizationNotices::beforeConfirming(),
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
                            $result = $userService->anonymize($record->id);
                        } else {
                            $dto = new AnonymizeUserDTO(
                                userId: $record->id,
                                contentAction: $data['content_action'] ?? 'anonymize',
                                transferToUserId: $data['transfer_to_user_id'] ?? null,
                            );
                            $result = $userService->anonymizeWithContentTransfer($dto);
                        }
                    } catch (PersonalDataErasureFailedException $exception) {
                        AnonymizationNotices::failed($exception);

                        return;
                    }

                    AnonymizationNotices::done($result);
                    $this->redirect(UserResource::getUrl('index'));
                }),
            ...array_filter([$this->knowledgeGuideAction('core.panel.impersonation')]),
        ];
    }
}
