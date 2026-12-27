<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Sources;

use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\SiteNotifications\Services\NoticesNamingPeopleInterface;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Domain\PersonalData\ValueObjects\PersonReference;
use App\Domain\SiteNotifications\Repositories\SiteNotificationPreferenceRepositoryInterface;
use App\Domain\SiteNotifications\Repositories\SiteNotificationRepositoryInterface;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Persistence\Eloquent\Models\SiteNotificationModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserSiteNotificationPreferenceModel;
use App\Infrastructure\PersonalData\Batches\RowsInBatches;
use App\Infrastructure\PersonalData\Batches\SectionsInBatches;
use Generator;
use Illuminate\Support\Facades\DB;

/**
 * The notices of the bell (core#1055, core#491): the person's own, with what they read, and their
 * choices. Never the text under the title nor where it leads: it may quote what somebody else wrote. Erasing also deletes the notices other people got because of this account (they name
 * it, core#537) and the mark of what the person last looked at.
 */
final class SiteNotificationsPersonalDataSource extends AccountScopedBatchPersonalDataSource
{
    public function __construct(
        private readonly SiteNotificationRepositoryInterface $notices,
        private readonly NoticesNamingPeopleInterface $naming,
        private readonly SiteNotificationPreferenceRepositoryInterface $preferences,
        private readonly NoticeCategoryNames $categories,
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
                PersonalDataLegalBasis::Contract,
            ),
            new PersonalDataCategoryDTO(
                __('personal_data.sources.site_notifications.categories.preferences'),
                __('personal_data.sources.site_notifications.categories.preferences_purpose'),
                PersonalDataLegalBasis::Contract,
            ),
        ];
    }

    protected function batchesForAccount(string $userId): iterable
    {
        return SectionsInBatches::of([
            'notices' => [[], $this->noticesOf($userId)],
            'preferences' => [[], $this->preferencesOf($userId)],
        ]);
    }

    /**
     * @return Generator<int, array{0: list<array<string, string|null>>, 1: list<PersonalDataRecordDTO>}>
     */
    private function noticesOf(string $userId): Generator
    {
        // Never by `notified_at`: the next notice of a group moves it, and the row would come twice
        foreach (RowsInBatches::of(SiteNotificationModel::query()->where('user_id', $userId), 'created_at') as $notices) {
            $data = [];
            $records = [];

            foreach ($notices as $notice) {
                $data[] = [
                    'category' => $notice->category,
                    'title' => $notice->title,
                    'notified_at' => $this->values->iso($notice->notified_at),
                    'read_at' => $this->values->iso($notice->read_at),
                    'hidden_at' => $this->values->iso($notice->hidden_at),
                ];
                $records[] = new PersonalDataRecordDTO(__('personal_data.sources.site_notifications.record'), [
                    $this->field('title') => $notice->title,
                    $this->field('notified_at') => $this->values->when($notice->notified_at),
                    $this->field('read_at') => $this->values->when($notice->read_at),
                ]);
            }

            yield [$data, $records];
        }
    }

    /**
     * @return Generator<int, array{0: list<array{category: string, enabled: bool}>, 1: list<PersonalDataRecordDTO>}>
     */
    private function preferencesOf(string $userId): Generator
    {
        $data = [];
        $fields = [];

        foreach (UserSiteNotificationPreferenceModel::query()->where('user_id', $userId)->orderBy('category')->get() as $preference) {
            $data[] = ['category' => $preference->category, 'enabled' => (bool) $preference->enabled];
            $fields[$preference->category] = $this->values->yesNo((bool) $preference->enabled);
        }

        if ($data !== []) {
            yield [$data, [new PersonalDataRecordDTO(__('personal_data.sources.site_notifications.preferences_record'), $this->categories->fields($fields))]];
        }
    }

    private function field(string $name): string
    {
        return __('personal_data.sources.site_notifications.fields.'.$name);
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
