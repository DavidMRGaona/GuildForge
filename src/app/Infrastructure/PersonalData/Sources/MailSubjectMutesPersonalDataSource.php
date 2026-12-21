<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Sources;

use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Infrastructure\Mail\Preferences\MailSubjectTypeLabel;
use App\Infrastructure\Persistence\Eloquent\Models\UserMailSubjectMuteModel;

/**
 * The subjects the person muted (core#1055, core#334): their labels may name a conversation or people.
 */
final class MailSubjectMutesPersonalDataSource extends AccountScopedPersonalDataSource
{
    public function __construct(private readonly PersonalDataValues $values) {}

    public function key(): string
    {
        return 'core.mail-subject-mutes';
    }

    public function label(): string
    {
        return __('personal_data.sources.mail_subject_mutes.label');
    }

    public function describe(): array
    {
        return [new PersonalDataCategoryDTO(
            __('personal_data.sources.mail_subject_mutes.categories.mutes'),
            __('personal_data.sources.mail_subject_mutes.categories.mutes_purpose'),
            PersonalDataLegalBasis::Consent,
        )];
    }

    protected function exportForAccount(string $userId): PersonalDataExportDTO
    {
        $mutes = UserMailSubjectMuteModel::query()->where('user_id', $userId)->orderBy('created_at')->get();

        if ($mutes->isEmpty()) {
            return PersonalDataExportDTO::nothing();
        }

        $field = static fn (string $name): string => __('personal_data.sources.mail_subject_mutes.fields.'.$name);
        $data = ['mutes' => []];
        $records = [];

        foreach ($mutes as $mute) {
            $data['mutes'][] = [
                'subject_type' => $mute->subject_type,
                'subject_id' => $mute->subject_id,
                'label' => $mute->label,
                'type_label' => $mute->type_label,
                'created_at' => $this->values->iso($mute->created_at),
            ];
            $records[] = new PersonalDataRecordDTO(__('personal_data.sources.mail_subject_mutes.record'), [
                $field('label') => $mute->label,
                $field('type') => $this->values->text(MailSubjectTypeLabel::translate($mute->type_label)),
                $field('created_at') => $this->values->when($mute->created_at),
            ]);
        }

        return new PersonalDataExportDTO($data, $records);
    }

    protected function eraseForAccount(string $userId): PersonalDataErasureDTO
    {
        UserMailSubjectMuteModel::query()->where('user_id', $userId)->delete();

        return PersonalDataErasureDTO::erased();
    }
}
