<?php

declare(strict_types=1);

namespace App\Filament\Actions;

use App\Domain\PersonalData\Exceptions\PersonalDataErasureFailedException;
use App\Domain\PersonalData\Exceptions\PersonalDataRequestRefusedException;
use App\Domain\PersonalData\Requests\PersonalDataRequestRefusal;
use App\Domain\Profiles\PublicName;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Support\AnonymizationNotices;
use App\Filament\Support\ArticlesOfAnonymized;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Requests\AccountAnonymizer;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/**
 * «Anonimizar», the same from the users table and from the user page: only a deactivated account, never
 * one's own, and written down in the log of personal data requests (core#1059). It cannot be undone, so a
 * box must be ticked, checked on the server too.
 */
final class AnonymizeAccountAction
{
    public const string NAME = 'anonymize';

    /**
     * @param  Closure(): UserModel|null  $recordResolver  on a page; a table gives each row's account itself
     */
    public static function make(?Closure $recordResolver = null): Action
    {
        $action = Action::make(self::NAME)
            ->authorize('delete')
            ->label(__('filament.users.actions.anonymize'))
            ->icon('heroicon-o-eye-slash')
            ->color('danger')
            ->visible(static fn (UserModel $record): bool => $record->trashed() && $record->anonymized_at === null && $record->id !== Auth::id())
            ->modalHeading(static fn (UserModel $record): string => __('filament.users.actions.anonymizeModal.heading', ['name' => PublicName::orAccountName($record->display_name, $record->name)]))
            ->modalDescription(static function (UserModel $record): string {
                $articles = ArticlesOfAnonymized::count((string) $record->id);

                return $articles === 0
                    ? __('filament.users.actions.anonymizeModal.noContent')
                    : __('filament.users.actions.anonymizeModal.hasContent', [
                        'content' => trans_choice('filament.users.actions.anonymizeModal.articlesCount', $articles, ['count' => $articles]),
                    ]);
            })
            ->modalIcon('heroicon-o-exclamation-triangle')
            ->modalIconColor('danger')
            ->schema(static fn (UserModel $record): array => [
                ...AnonymizationNotices::beforeConfirming(),
                ...ArticlesOfAnonymized::fields((string) $record->id),
                Checkbox::make('confirmation')
                    ->label(__('filament.users.actions.anonymizeModal.confirmation'))
                    ->accepted()
                    ->required(),
            ])
            ->modalSubmitActionLabel(__('filament.users.actions.anonymizeModal.confirm'))
            ->action(static function (UserModel $record, array $data, Component $livewire): void {
                try {
                    $result = app(AccountAnonymizer::class)->anonymize((string) Auth::id(), (string) $record->id, ArticlesOfAnonymized::receiver($data), self::assertDeactivated(...));
                } catch (PersonalDataErasureFailedException $exception) {
                    AnonymizationNotices::failed($exception);

                    return;
                } catch (PersonalDataRequestRefusedException $refused) {
                    Notification::make()
                        ->title(__('personal_data.requests.refused.'.$refused->reason->value))
                        ->danger()
                        ->persistent()
                        ->send();

                    if ($refused->reason === PersonalDataRequestRefusal::NotDeactivated && $livewire instanceof EditUser) {
                        // Read again whole: the page still shows it as deactivated
                        $livewire->redirect(UserResource::getUrl('edit', ['record' => $record]));
                    }

                    return;
                }

                AnonymizationNotices::done($result);

                if ($livewire instanceof EditUser) {
                    $livewire->redirect(UserResource::getUrl('index'));
                }
            });

        return $recordResolver instanceof Closure ? $action->record($recordResolver) : $action;
    }

    /**
     * Asked with the account locked: one restored while the dialog was open is in use again (core#1271).
     *
     * @throws PersonalDataRequestRefusedException
     */
    private static function assertDeactivated(UserModel $user): void
    {
        if (! $user->trashed()) {
            throw PersonalDataRequestRefusedException::because(PersonalDataRequestRefusal::NotDeactivated);
        }
    }
}
