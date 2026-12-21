<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Sources;

use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\PersonalData\Services\DataExportsInterface;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Infrastructure\Persistence\Eloquent\Models\PersonalDataExportModel;

/**
 * When the person asked for a copy of their data (core#1058). Never the copies themselves nor where
 * they are kept; erasing takes them away with their files, after the commit.
 */
final class DataExportsPersonalDataSource extends AccountScopedPersonalDataSource
{
    public function __construct(
        private readonly DataExportsInterface $exports,
        private readonly PersonalDataValues $values,
    ) {}

    public function key(): string
    {
        return 'core.data-exports';
    }

    public function label(): string
    {
        return __('personal_data.sources.data_exports.label');
    }

    public function describe(): array
    {
        return [new PersonalDataCategoryDTO(
            __('personal_data.sources.data_exports.categories.requests'),
            __('personal_data.sources.data_exports.categories.requests_purpose'),
            PersonalDataLegalBasis::LegalObligation,
        )];
    }

    protected function exportForAccount(string $userId): PersonalDataExportDTO
    {
        $requests = PersonalDataExportModel::query()->where('user_id', $userId)->orderBy('requested_at')->get();

        if ($requests->isEmpty()) {
            return PersonalDataExportDTO::nothing();
        }

        $data = [];
        $records = [];

        foreach ($requests as $request) {
            $data[] = [
                'requested_at' => $this->values->iso($request->requested_at),
                'expires_at' => $this->values->iso($request->expires_at),
            ];
            $records[] = new PersonalDataRecordDTO(__('personal_data.sources.data_exports.record'), [
                __('personal_data.sources.data_exports.fields.requested_at') => $this->values->when($request->requested_at),
                __('personal_data.sources.data_exports.fields.expires_at') => $this->values->when($request->expires_at),
            ]);
        }

        return new PersonalDataExportDTO(['requests' => $data], $records);
    }

    protected function eraseForAccount(string $userId): PersonalDataErasureDTO
    {
        $this->exports->forget($userId);

        return PersonalDataErasureDTO::erased();
    }
}
