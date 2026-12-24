<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Sources;

use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\Profiles\Services\UserProfileServiceInterface;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileHandleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;

/**
 * The public profile (core#1055): address, «Sobre mí», banner, visibility and the addresses it had.
 * Erasing it is UserProfileServiceInterface::forget(): the row and the banner go, the addresses stay
 * reserved as bare hashes, so nobody else ever gets them.
 */
final class PublicProfilePersonalDataSource extends AccountScopedPersonalDataSource
{
    public function __construct(
        private readonly UserProfileServiceInterface $profiles,
        private readonly PersonalDataValues $values,
    ) {}

    public function key(): string
    {
        return 'core.public-profile';
    }

    public function label(): string
    {
        return __('personal_data.sources.public_profile.label');
    }

    public function describe(): array
    {
        return [
            new PersonalDataCategoryDTO(
                __('personal_data.sources.public_profile.categories.profile'),
                __('personal_data.sources.public_profile.categories.profile_purpose'),
                PersonalDataLegalBasis::Contract,
            ),
            new PersonalDataCategoryDTO(
                __('personal_data.sources.public_profile.categories.profile_content'),
                __('personal_data.sources.public_profile.categories.profile_content_purpose'),
                PersonalDataLegalBasis::Consent,
            ),
        ];
    }

    protected function exportForAccount(string $userId): PersonalDataExportDTO
    {
        $profile = UserProfileModel::query()->find($userId);
        $handles = UserProfileHandleModel::query()->where('user_id', $userId)->whereNotNull('handle')->orderBy('handle')->get();

        if (! $profile instanceof UserProfileModel && $handles->isEmpty()) {
            return PersonalDataExportDTO::nothing();
        }

        $field = static fn (string $name): string => __('personal_data.sources.public_profile.fields.'.$name);
        $data = [];
        $records = [];

        if ($profile instanceof UserProfileModel) {
            $data['profile'] = [
                'handle' => $profile->handle,
                'visibility' => $profile->visibility->value,
                'bio' => $profile->bio,
                'banner_public_id' => $profile->banner_public_id,
                'show_membership' => (bool) $profile->show_membership,
                'created_at' => $this->values->iso($profile->created_at),
            ];
            $records[] = new PersonalDataRecordDTO(__('personal_data.sources.public_profile.record'), [
                $field('handle') => '/miembros/'.$profile->handle,
                $field('visibility') => __('personal_data.sources.public_profile.visibilities.'.$profile->visibility->value),
                $field('bio') => $this->values->text($profile->bio),
                $field('banner') => $this->values->yesNo(is_string($profile->banner_public_id) && $profile->banner_public_id !== ''),
                $field('show_membership') => $this->values->yesNo((bool) $profile->show_membership),
                $field('created_at') => $this->values->when($profile->created_at),
            ]);
        }

        $data['handles'] = [];
        foreach ($handles as $handle) {
            $data['handles'][] = ['handle' => $handle->handle, 'retired_at' => $this->values->iso($handle->retired_at)];
            $records[] = new PersonalDataRecordDTO(__('personal_data.sources.public_profile.handles_record'), [
                $field('handle') => '/miembros/'.$handle->handle,
                $field('current') => $this->values->yesNo($handle->retired_at === null),
                $field('retired_at') => $this->values->when($handle->retired_at),
            ]);
        }

        return new PersonalDataExportDTO($data, $records);
    }

    protected function eraseForAccount(string $userId): PersonalDataErasureDTO
    {
        $this->profiles->forget($userId);

        return PersonalDataErasureDTO::erased();
    }
}
