<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Sources;

use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserTwoFactorModel;
use Illuminate\Support\Facades\DB;

/**
 * Two-factor authentication (core#1055, core#768): whether it is on, since when and how many
 * recovery codes are left. Never the secret, a pending one or the codes. Erasing deletes the row.
 */
final class TwoFactorPersonalDataSource extends AccountScopedPersonalDataSource
{
    public function __construct(private readonly PersonalDataValues $values) {}

    public function key(): string
    {
        return 'core.two-factor';
    }

    public function label(): string
    {
        return __('personal_data.sources.two_factor.label');
    }

    public function describe(): array
    {
        return [new PersonalDataCategoryDTO(
            __('personal_data.sources.two_factor.categories.two_factor'),
            __('personal_data.sources.two_factor.categories.two_factor_purpose'),
            PersonalDataLegalBasis::LegitimateInterests,
        )];
    }

    protected function exportForAccount(string $userId): PersonalDataExportDTO
    {
        $row = UserTwoFactorModel::query()->find($userId);

        if (! $row instanceof UserTwoFactorModel) {
            return PersonalDataExportDTO::nothing();
        }

        $enabled = $row->confirmed_at !== null;
        $left = $enabled ? count($row->recovery_codes ?? []) : 0;
        $field = static fn (string $name): string => __('personal_data.sources.two_factor.fields.'.$name);

        return new PersonalDataExportDTO(
            ['enabled' => $enabled, 'since' => $this->values->iso($row->confirmed_at), 'recovery_codes_left' => $left],
            [new PersonalDataRecordDTO(__('personal_data.sources.two_factor.record'), [
                $field('enabled') => $this->values->yesNo($enabled),
                $field('since') => $this->values->when($row->confirmed_at),
                $field('recovery_codes_left') => (string) $left,
            ])],
        );
    }

    /**
     * The `users` row is locked first, then `user_two_factor`, in the order every two-factor change
     * takes them (core#768), so an erasure never deadlocks with one.
     */
    protected function eraseForAccount(string $userId): PersonalDataErasureDTO
    {
        DB::transaction(static function () use ($userId): void {
            UserModel::query()->withTrashed()->whereKey($userId)->lockForUpdate()->first();
            UserTwoFactorModel::query()->where('user_id', $userId)->delete();
        });

        return PersonalDataErasureDTO::erased();
    }
}
