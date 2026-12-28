<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Sources;

use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Infrastructure\Media\Services\ProfilePictureReleaser;
use App\Infrastructure\Persistence\Eloquent\Models\AccountDeactivationReasonModel;
use App\Infrastructure\Persistence\Eloquent\Models\AccountDeletionModel;
use App\Infrastructure\Persistence\Eloquent\Models\AccountInactivityNoticeModel;
use App\Infrastructure\Persistence\Eloquent\Models\DeactivatedAccountModel;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\PasswordResetLinks;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * The account itself (core#1055): name, public name, addresses, picture and roles. Erasing it is
 * the anonymization of the `users` row: the reader runs it after every other source, so they all
 * still find the account as it was. Bots are not people and are never read here; deactivated
 * accounts are. An anonymized account hands nothing over.
 */
final class AccountPersonalDataSource extends AccountScopedPersonalDataSource
{
    public const string KEY = 'core.account';

    public function __construct(
        private readonly SettingsServiceInterface $settings,
        private readonly PersonalDataValues $values,
        private readonly ProfilePictureReleaser $pictures,
        private readonly PasswordResetLinks $resetLinks,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('personal_data.sources.account.label');
    }

    public function describe(): array
    {
        return [
            new PersonalDataCategoryDTO(
                __('personal_data.sources.account.categories.identity'),
                __('personal_data.sources.account.categories.identity_purpose'),
                PersonalDataLegalBasis::Contract,
            ),
            new PersonalDataCategoryDTO(
                __('personal_data.sources.account.categories.photo'),
                __('personal_data.sources.account.categories.photo_purpose'),
                PersonalDataLegalBasis::Consent,
            ),
            new PersonalDataCategoryDTO(
                __('personal_data.sources.account.categories.roles'),
                __('personal_data.sources.account.categories.roles_purpose'),
                PersonalDataLegalBasis::Contract,
            ),
            new PersonalDataCategoryDTO(
                __('personal_data.sources.account.categories.use'),
                __('personal_data.sources.account.categories.use_purpose'),
                PersonalDataLegalBasis::LegitimateInterests,
            ),
            new PersonalDataCategoryDTO(
                __('personal_data.sources.account.categories.password_reset'),
                __('personal_data.sources.account.categories.password_reset_purpose'),
                PersonalDataLegalBasis::Contract,
            ),
            new PersonalDataCategoryDTO(
                __('personal_data.sources.account.categories.terms'),
                __('personal_data.sources.account.categories.terms_purpose'),
                PersonalDataLegalBasis::Contract,
            ),
        ];
    }

    protected function exportForAccount(string $userId): PersonalDataExportDTO
    {
        $user = $this->account($userId);

        if (! $user instanceof UserModel || $user->anonymized_at !== null) {
            return PersonalDataExportDTO::nothing();
        }

        /** @var array<string, string|null> $roles technical name => the name the site gives it */
        $roles = $user->roles()->orderBy('roles.name')->pluck('roles.display_name', 'roles.name')->all();
        $roleNames = array_map(static fn (string $name, ?string $displayName): string => trim((string) $displayName) !== '' ? (string) $displayName : $name, array_keys($roles), $roles);
        $deletion = AccountDeletionModel::query()->where('user_id', (string) $user->id)->first();
        $notice = AccountInactivityNoticeModel::query()->find((string) $user->id);
        $deactivated = DeactivatedAccountModel::query()->find((string) $user->id);
        // Only what was written for them to read
        $whyDeactivated = AccountDeactivationReasonModel::query()->where('user_id', (string) $user->id)->value('reason');
        $resetRequestedAt = $this->resetLinks->requestedAt($user->email);
        // When that version was kept, so they can tell which text it was (core#1308)
        $terms = $user->terms_version_id === null ? null : LegalPageVersionModel::query()->withoutTexts()->find($user->terms_version_id);
        $field = static fn (string $name): string => __('personal_data.sources.account.fields.'.$name);

        return new PersonalDataExportDTO(
            [
                'id' => (string) $user->id,
                'name' => $user->name,
                'display_name' => $user->display_name,
                'email' => $user->email,
                'pending_email' => $user->pending_email,
                'email_verified_at' => $this->values->iso($user->email_verified_at),
                'avatar_public_id' => $user->avatar_public_id,
                'created_at' => $this->values->iso($user->created_at),
                'last_active_at' => $this->values->iso($user->last_active_at),
                'inactivity_notice_sent_at' => $this->values->iso($notice?->sent_at),
                'inactivity_leaves_at' => $this->values->iso($notice?->leaves_at),
                'inactivity_notice_undelivered_at' => $this->values->iso($notice?->undelivered_at),
                'deactivated_at' => $this->values->iso($user->deleted_at),
                'deactivation_reason' => $whyDeactivated,
                'deactivated_kept_at' => $this->values->iso($deactivated?->kept_at),
                'anonymization_notice_sent_at' => $this->values->iso($deactivated?->notice?->sent_at),
                'anonymized_from' => $this->values->iso($deactivated?->erases_at),
                'deletion_requested_at' => $this->values->iso($deletion?->requested_at),
                'deletion_due_at' => $this->values->iso($deletion?->due_at),
                'roles' => array_keys($roles),
                // That there is a link, never the link: with it anybody could enter the account
                'password_reset_requested_at' => $this->values->iso($resetRequestedAt),
                'terms_accepted_at' => $this->values->iso($user->terms_accepted_at),
                'terms_version_id' => $user->terms_version_id,
                'terms_version_saved_at' => $this->values->iso($terms?->created_at),
            ],
            [new PersonalDataRecordDTO(__('personal_data.sources.account.record'), [
                $field('name') => $user->name,
                $field('display_name') => $this->values->text($user->display_name),
                $field('email') => $user->email,
                $field('pending_email') => $this->values->text($user->pending_email),
                $field('email_verified_at') => $this->values->when($user->email_verified_at),
                $field('avatar') => $this->values->yesNo($user->avatar_public_id !== null && $user->avatar_public_id !== ''),
                $field('created_at') => $this->values->when($user->created_at),
                $field('last_active_at') => $this->values->when($user->last_active_at),
                ...($notice?->sent_at instanceof Carbon ? [$field('inactivity_notice_sent_at') => $this->values->when($notice->sent_at)] : []),
                ...($notice?->undelivered_at instanceof Carbon ? [$field('inactivity_notice_undelivered_at') => $this->values->when($notice->undelivered_at)] : []),
                $field('deactivated_at') => $this->values->when($user->deleted_at),
                ...(is_string($whyDeactivated) ? [$field('deactivation_reason') => $whyDeactivated] : []),
                ...($deactivated?->kept_at instanceof Carbon ? [$field('deactivated_kept_at') => $this->values->when($deactivated->kept_at)] : []),
                ...($deactivated?->erases_at instanceof Carbon ? [$field('anonymized_from') => $this->values->when($deactivated->erases_at)] : []),
                $field('deletion_due_at') => $this->values->when($deletion?->due_at),
                $field('roles') => $this->values->text(implode(', ', $roleNames)),
                ...($resetRequestedAt instanceof Carbon ? [$field('password_reset_requested_at') => $this->values->when($resetRequestedAt)] : []),
                ...($user->terms_accepted_at instanceof Carbon ? [
                    $field('terms_accepted_at') => $this->values->when($user->terms_accepted_at),
                    $field('terms_version') => $this->termsVersion($user->terms_version_id, $terms),
                ] : []),
            ])],
        );
    }

    /**
     * The picture is taken away without the model's events and let go of here, only once the erasure
     * commits: a later failure rolls back with the file still there. The reader runs this source
     * last all the same.
     */
    protected function eraseForAccount(string $userId): PersonalDataErasureDTO
    {
        $user = $this->account($userId);

        if (! $user instanceof UserModel) {
            return PersonalDataErasureDTO::erased();
        }

        if ($user->anonymized_at === null) {
            $anonymousName = $this->settings->get('anonymized_user_name', 'Anónimo');
            $avatar = $user->avatar_public_id;

            // While the address is still known
            $this->resetLinks->forget($user->email);
            $user->update([
                'name' => is_string($anonymousName) && trim($anonymousName) !== '' ? $anonymousName : 'Anónimo',
                'display_name' => null,
                'email' => 'anonymized_'.$user->id.'@anonymous.local',
                'pending_email' => null,
                'password' => Hash::make(Str::random(32)),
                'anonymized_at' => now(),
            ]);

            if (is_string($avatar) && $avatar !== '') {
                UserModel::query()->withTrashed()->whereKey($user->id)->update(['avatar_public_id' => null]);
                $this->pictures->release($avatar);
            }
        }

        // When it was last used (core#1060) and the terms it accepted (core#1308) go too, without the model's events
        UserModel::query()->withTrashed()->whereKey($user->id)->update(['last_active_at' => null, 'terms_accepted_at' => null, 'terms_version_id' => null]);
        AccountInactivityNoticeModel::query()->whereKey((string) $user->id)->delete();

        // Deactivated by the administration (core#1265): neither kept any longer nor about to go
        DeactivatedAccountModel::query()->whereKey((string) $user->id)->delete();
        AccountDeactivationReasonModel::query()->where('user_id', (string) $user->id)->delete();

        // On its way out (core#1057): nothing is left to wait for, nor to cancel
        AccountDeletionModel::query()->where('user_id', (string) $user->id)->delete();

        return PersonalDataErasureDTO::anonymized();
    }

    private function termsVersion(?string $id, ?LegalPageVersionModel $version): string
    {
        return match (true) {
            $id === null => __('personal_data.sources.account.terms_version_unknown'),
            ! $version instanceof LegalPageVersionModel => __('personal_data.sources.account.terms_version_gone', ['id' => $id]),
            default => __('personal_data.sources.account.terms_version_saved', ['when' => $this->values->when($version->created_at), 'id' => $id]),
        };
    }

    private function account(string $userId): ?UserModel
    {
        return UserModel::query()->withTrashed()->find($userId);
    }
}
