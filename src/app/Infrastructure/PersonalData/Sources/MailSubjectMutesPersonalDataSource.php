<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Sources;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Domain\Mail\Repositories\MailSubjectMuteRepositoryInterface;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Mail\Preferences\CurrentMailSubjectTitles;
use App\Infrastructure\Mail\Preferences\MailSubjectTypeLabel;
use App\Infrastructure\Persistence\Eloquent\Models\UserMailSubjectMuteModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;

/**
 * The subjects the person muted (core#1055, core#334), and the titles stored with everybody's: free
 * text that may name anybody, so nobody can tell which ones name the person. Erasing whoever it is,
 * an account or not, empties them all; the things stay muted (core#1228).
 */
final readonly class MailSubjectMutesPersonalDataSource implements PersonalDataSourceInterface
{
    public function __construct(
        private PersonalDataValues $values,
        private MailSubjectMuteRepositoryInterface $mutes,
        private CurrentMailSubjectTitles $titles,
    ) {}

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
            PersonalDataLegalBasis::Contract,
        )];
    }

    public function exportFor(PersonalDataSubject $subject): PersonalDataExportDTO
    {
        $userId = $subject->userId();
        $user = $userId === null ? null : UserModel::query()->withTrashed()->find($userId);

        if (! $user instanceof UserModel) {
            return PersonalDataExportDTO::nothing();
        }

        // The titles the list shows: one stored may name somebody else whose data was erased since
        $mutes = $this->titles->refresh($user, array_reverse($this->mutes->mutedFor(UserId::fromString($user->id))));

        if ($mutes === []) {
            return PersonalDataExportDTO::nothing();
        }

        $field = static fn (string $name): string => __('personal_data.sources.mail_subject_mutes.fields.'.$name);
        $data = ['mutes' => []];
        $records = [];

        foreach ($mutes as $mute) {
            $data['mutes'][] = [
                'subject_type' => $mute->type,
                'subject_id' => $mute->id,
                'label' => $mute->label,
                'type_label' => $mute->typeLabel,
                'created_at' => $this->values->iso($mute->mutedAt),
            ];
            $records[] = new PersonalDataRecordDTO(__('personal_data.sources.mail_subject_mutes.record'), [
                $field('label') => $this->values->text($mute->label),
                $field('type') => $this->values->text(MailSubjectTypeLabel::translate($mute->typeLabel)),
                $field('created_at') => $this->values->when($mute->mutedAt),
            ]);
        }

        return new PersonalDataExportDTO($data, $records);
    }

    public function eraseFor(PersonalDataSubject $subject): PersonalDataErasureDTO
    {
        $userId = $subject->userId();

        if ($userId !== null) {
            UserMailSubjectMuteModel::query()->where('user_id', $userId)->delete();
        }

        $this->mutes->forgetTitles();

        return PersonalDataErasureDTO::erased();
    }
}
