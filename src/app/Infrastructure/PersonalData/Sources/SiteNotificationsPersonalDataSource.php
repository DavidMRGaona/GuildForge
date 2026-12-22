<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Sources;

use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\SiteNotifications\Services\NoticesNamingPeopleInterface;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Domain\PersonalData\ValueObjects\PersonReference;
use App\Domain\SiteNotifications\Repositories\SiteNotificationPreferenceRepositoryInterface;
use App\Domain\SiteNotifications\Repositories\SiteNotificationRepositoryInterface;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Persistence\Eloquent\Models\SiteNotificationModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserSiteNotificationPreferenceModel;
use Illuminate\Support\Facades\DB;

/**
 * The notices of the bell (core#1055, core#491): the person's own, with what they read, and their
 * choices. Erasing also deletes the notices other people got because of this account (they name
 * it, core#537) and the mark of what the person last looked at.
 */
final class SiteNotificationsPersonalDataSource extends AccountScopedPersonalDataSource
{
    public function __construct(
        private readonly SiteNotificationRepositoryInterface $notices,
        private readonly NoticesNamingPeopleInterface $naming,
        private readonly SiteNotificationPreferenceRepositoryInterface $preferences,
        private readonly PersonalDataValues $values,
    ) {}

    public function key(): string
    {
        return 'core.site-notifications';
    }

    public function label(): string
    {
        return __('personal_data.sources.site_notifications.label');
    }

    public function describe(): array
    {
        return [
            new PersonalDataCategoryDTO(
                __('personal_data.sources.site_notifications.categories.notices'),
                __('personal_data.sources.site_notifications.categories.notices_purpose'),
                PersonalDataLegalBasis::LegitimateInterests,
            ),
            new PersonalDataCategoryDTO(
                __('personal_data.sources.site_notifications.categories.preferences'),
                __('personal_data.sources.site_notifications.categories.preferences_purpose'),
                PersonalDataLegalBasis::Consent,
            ),
        ];
    }

    protected function exportForAccount(string $userId): PersonalDataExportDTO
    {
        $notices = SiteNotificationModel::query()->where('user_id', $userId)->orderBy('notified_at')->get();
        $preferences = UserSiteNotificationPreferenceModel::query()->where('user_id', $userId)->orderBy('category')->get();

        if ($notices->isEmpty() && $preferences->isEmpty()) {
            return PersonalDataExportDTO::nothing();
        }

        $field = static fn (string $name): string => __('personal_data.sources.site_notifications.fields.'.$name);
        $data = ['notices' => [], 'preferences' => []];
        $records = [];

        foreach ($notices as $notice) {
            $data['notices'][] = [
                'category' => $notice->category,
                'title' => $notice->title,
                'body' => $notice->body,
                'url' => $notice->url,
                'notified_at' => $this->values->iso($notice->notified_at),
                'read_at' => $this->values->iso($notice->read_at),
                'hidden_at' => $this->values->iso($notice->hidden_at),
            ];
            $records[] = new PersonalDataRecordDTO(__('personal_data.sources.site_notifications.record'), [
                $field('title') => $notice->title,
                $field('body') => $this->values->text($notice->body),
                $field('url') => $notice->url,
                $field('notified_at') => $this->values->when($notice->notified_at),
                $field('read_at') => $this->values->when($notice->read_at),
            ]);
        }

        $fields = [];
        foreach ($preferences as $preference) {
            $data['preferences'][] = ['category' => $preference->category, 'enabled' => (bool) $preference->enabled];
            $fields[$preference->category] = $this->values->yesNo((bool) $preference->enabled);
        }

        if ($fields !== []) {
            $records[] = new PersonalDataRecordDTO(__('personal_data.sources.site_notifications.preferences_record'), $fields);
        }

        return new PersonalDataExportDTO($data, $records);
    }

    protected function eraseForAccount(string $userId): PersonalDataErasureDTO
    {
        DB::transaction(function () use ($userId): void {
            // What other people were told by or about this account names it too, digest lines included
            // (core#537, core#1152)
            $this->naming->forget([PersonReference::account($userId)]);
            $this->notices->deleteForUser(UserId::fromString($userId));
            $this->preferences->deleteForUser(UserId::fromString($userId));
            DB::table('user_site_notification_seen')->where('user_id', $userId)->delete();
        });

        return PersonalDataErasureDTO::erased();
    }
}
