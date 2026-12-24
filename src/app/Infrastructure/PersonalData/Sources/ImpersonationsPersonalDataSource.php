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
 * never handed over to the target; an administrator gets their own (when, how, address and browser,
 * never whom). The record is the association's security log and stays until its period ends
 * (`internal_logs`, core#1266): as the target it keeps only
 * ids, which name nobody once the account is anonymized; as the one who impersonated it loses the
 * address and the browser. Erasing answers Anonymized.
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
        $field = static fn (string $name): string => __('personal_data.sources.impersonations.fields.'.$name);
        $data = ['impersonations' => [], 'performed' => []];
        $records = [];

        foreach (ImpersonationLogEntryModel::query()->where('target_id', $userId)->orderBy('started_at')->get() as $entry) {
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
                $field('ended_reason') => $this->reason($reason),
            ]);
        }

        // An administrator's own: when, how, and from which address and browser; never whom
        foreach (ImpersonationLogEntryModel::query()->where('impersonator_id', $userId)->orderBy('started_at')->get() as $entry) {
            $reason = $entry->ended_reason?->value;
            $data['performed'][] = [
                'mode' => $entry->mode->value,
                'started_at' => $this->values->iso($entry->started_at),
                'ended_at' => $this->values->iso($entry->ended_at),
                'ended_reason' => $reason,
                'ip' => $entry->ip,
                'user_agent' => $entry->user_agent,
            ];
            $records[] = new PersonalDataRecordDTO(__('personal_data.sources.impersonations.performed_record'), [
                $field('mode') => __('personal_data.sources.impersonations.modes.'.$entry->mode->value),
                $field('started_at') => $this->values->when($entry->started_at),
                $field('ended_at') => $this->values->when($entry->ended_at),
                $field('ended_reason') => $this->reason($reason),
                $field('ip') => $this->values->text($entry->ip),
                $field('user_agent') => $this->values->text($entry->user_agent),
            ]);
        }

        return $records === [] ? PersonalDataExportDTO::nothing() : new PersonalDataExportDTO($data, $records);
    }

    /**
     * The log stays until its period ends: as the target, it names an id that no longer leads to anybody; as the one who
     * impersonated, the address and the browser go.
     */
    protected function eraseForAccount(string $userId): PersonalDataErasureDTO
    {
        ImpersonationLogEntryModel::query()
            ->where('impersonator_id', $userId)
            ->where(static fn ($query) => $query->whereNotNull('ip')->orWhereNotNull('user_agent'))
            ->update(['ip' => null, 'user_agent' => null]);

        return PersonalDataErasureDTO::anonymized();
    }

    private function reason(?string $reason): string
    {
        return $reason === null ? __('personal_data.values.none') : __('personal_data.sources.impersonations.reasons.'.$reason);
    }
}
