<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Sources;

use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Infrastructure\Persistence\Eloquent\Models\ImpersonationLogEntryModel;

/**
 * When the administration saw the site as the person's account (core#1055, core#569): dates, mode and
 * how it ended. Who impersonated, and from which address and browser, are that administrator's data,
 * never handed over. The record is the association's security log and keeps only ids: once the
 * account is anonymized it names nobody, so erasing changes nothing and answers Anonymized.
 */
final class ImpersonationsPersonalDataSource extends AccountScopedPersonalDataSource
{
    public function __construct(private readonly PersonalDataValues $values) {}

    public function key(): string
    {
        return 'core.impersonations';
    }

    public function label(): string
    {
        return __('personal_data.sources.impersonations.label');
    }

    public function describe(): array
    {
        return [new PersonalDataCategoryDTO(
            __('personal_data.sources.impersonations.categories.impersonations'),
            __('personal_data.sources.impersonations.categories.impersonations_purpose'),
            PersonalDataLegalBasis::LegitimateInterests,
        )];
    }

    protected function exportForAccount(string $userId): PersonalDataExportDTO
    {
        $entries = ImpersonationLogEntryModel::query()->where('target_id', $userId)->orderBy('started_at')->get();

        if ($entries->isEmpty()) {
            return PersonalDataExportDTO::nothing();
        }

        $field = static fn (string $name): string => __('personal_data.sources.impersonations.fields.'.$name);
        $data = ['impersonations' => []];
        $records = [];

        foreach ($entries as $entry) {
            $reason = $entry->ended_reason?->value;
            $data['impersonations'][] = [
                'mode' => $entry->mode->value,
                'started_at' => $this->values->iso($entry->started_at),
                'ended_at' => $this->values->iso($entry->ended_at),
                'ended_reason' => $reason,
            ];
            $records[] = new PersonalDataRecordDTO(__('personal_data.sources.impersonations.record'), [
                $field('mode') => __('personal_data.sources.impersonations.modes.'.$entry->mode->value),
                $field('started_at') => $this->values->when($entry->started_at),
                $field('ended_at') => $this->values->when($entry->ended_at),
                $field('ended_reason') => $reason === null ? __('personal_data.values.none') : __('personal_data.sources.impersonations.reasons.'.$reason),
            ]);
        }

        return new PersonalDataExportDTO($data, $records);
    }

    protected function eraseForAccount(string $userId): PersonalDataErasureDTO
    {
        return PersonalDataErasureDTO::anonymized();
    }
}
