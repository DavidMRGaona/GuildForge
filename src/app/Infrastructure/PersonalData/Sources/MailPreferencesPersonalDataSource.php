<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Sources;

use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Domain\Mail\Repositories\MailDigestItemRepositoryInterface;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Domain\PersonalData\ValueObjects\PersonReference;
use App\Infrastructure\Persistence\Eloquent\Models\UserMailDigestItemModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserMailPauseModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserMailPreferenceModel;
use Illuminate\Support\Facades\DB;

/**
 * The mail preferences (core#1055): which categories the person wants, by mail or in the daily
 * digest, the pause, and the lines waiting for their digest. Muted subjects are a source of their own.
 */
final class MailPreferencesPersonalDataSource extends AccountScopedPersonalDataSource
{
    public function __construct(
        private readonly MailCategoryRegistryInterface $categories,
        private readonly PersonalDataValues $values,
        private readonly MailDigestItemRepositoryInterface $digestItems,
    ) {}

    public function key(): string
    {
        return 'core.mail-preferences';
    }

    public function label(): string
    {
        return __('personal_data.sources.mail_preferences.label');
    }

    public function describe(): array
    {
        return [new PersonalDataCategoryDTO(
            __('personal_data.sources.mail_preferences.categories.preferences'),
            __('personal_data.sources.mail_preferences.categories.preferences_purpose'),
            PersonalDataLegalBasis::Consent,
        )];
    }

    protected function exportForAccount(string $userId): PersonalDataExportDTO
    {
        $preferences = UserMailPreferenceModel::query()->where('user_id', $userId)->orderBy('category')->get();
        $pause = UserMailPauseModel::query()->find($userId);
        $digest = UserMailDigestItemModel::query()->where('user_id', $userId)->orderBy('created_at')->get();

        if ($preferences->isEmpty() && ! $pause instanceof UserMailPauseModel && $digest->isEmpty()) {
            return PersonalDataExportDTO::nothing();
        }

        $field = static fn (string $name): string => __('personal_data.sources.mail_preferences.fields.'.$name);
        $data = ['preferences' => [], 'paused_until' => null, 'digest' => []];
        $records = [];

        $fields = [];
        foreach ($preferences as $preference) {
            $data['preferences'][] = ['category' => $preference->category, 'enabled' => (bool) $preference->enabled, 'digest' => (bool) $preference->digest];
            // The category's label when it is still offered, its key otherwise
            $fields[$this->categories->find($preference->category)->label ?? $preference->category] = $this->values->yesNo((bool) $preference->enabled)
                .((bool) $preference->digest ? ' · '.$field('digest') : '');
        }

        if ($fields !== []) {
            $records[] = new PersonalDataRecordDTO(__('personal_data.sources.mail_preferences.record'), $fields);
        }

        if ($pause instanceof UserMailPauseModel) {
            $data['paused_until'] = $this->values->iso($pause->paused_until);
            $records[] = new PersonalDataRecordDTO(__('personal_data.sources.mail_preferences.pause_record'), [
                $field('until') => $this->values->when($pause->paused_until),
            ]);
        }

        foreach ($digest as $item) {
            $data['digest'][] = ['category' => $item->category, 'line' => $item->line, 'url' => $item->url, 'created_at' => $this->values->iso($item->created_at)];
            $records[] = new PersonalDataRecordDTO(__('personal_data.sources.mail_preferences.digest_record'), [
                $field('line') => $item->line,
                $field('created_at') => $this->values->when($item->created_at),
            ]);
        }

        return new PersonalDataExportDTO($data, $records);
    }

    protected function eraseForAccount(string $userId): PersonalDataErasureDTO
    {
        DB::transaction(function () use ($userId): void {
            UserMailPreferenceModel::query()->where('user_id', $userId)->delete();
            UserMailPauseModel::query()->where('user_id', $userId)->delete();
            UserMailDigestItemModel::query()->where('user_id', $userId)->delete();
            // Lines of other people's digests that this account caused or that name it (core#537, core#1152)
            $this->digestItems->deleteForActor($userId);
            $this->digestItems->deleteNaming([PersonReference::account($userId)]);
        });

        return PersonalDataErasureDTO::erased();
    }
}
