<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Sources;

use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Infrastructure\Persistence\Eloquent\Models\UserWebPushPreferenceModel;
use App\Infrastructure\Persistence\Eloquent\Models\WebPushSubscriptionModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;

/**
 * Browser push (core#1055, core#803): which browsers get notices and which kinds the person wants
 * there. The endpoint and the browser's keys are secrets of the push service and never handed over.
 */
final class WebPushPersonalDataSource extends AccountScopedPersonalDataSource
{
    public function __construct(
        private readonly NoticeCategoryNames $categories,
        private readonly PersonalDataValues $values,
    ) {}

    public function key(): string
    {
        return 'core.web-push';
    }

    public function label(): string
    {
        return __('personal_data.sources.web_push.label');
    }

    public function describe(): array
    {
        return [new PersonalDataCategoryDTO(
            __('personal_data.sources.web_push.categories.subscriptions'),
            __('personal_data.sources.web_push.categories.subscriptions_purpose'),
            PersonalDataLegalBasis::Consent,
        )];
    }

    protected function exportForAccount(string $userId): PersonalDataExportDTO
    {
        $subscriptions = WebPushSubscriptionModel::query()->where('user_id', $userId)->orderBy('created_at')->get();
        /** @var list<string> $categories */
        $categories = UserWebPushPreferenceModel::query()->where('user_id', $userId)->orderBy('category')->pluck('category')->all();

        if ($subscriptions->isEmpty() && $categories === []) {
            return PersonalDataExportDTO::nothing();
        }

        $field = static fn (string $name): string => __('personal_data.sources.web_push.fields.'.$name);
        $data = ['subscriptions' => [], 'categories' => $categories];
        $records = [];

        foreach ($subscriptions as $subscription) {
            $data['subscriptions'][] = [
                'browser' => $subscription->browser,
                'platform' => $subscription->platform,
                'created_at' => $this->values->iso($subscription->created_at),
                'last_used_at' => $this->values->iso($subscription->last_used_at),
            ];
            $records[] = new PersonalDataRecordDTO(__('personal_data.sources.web_push.record'), [
                $field('browser') => $this->name('browsers', $subscription->browser),
                $field('platform') => $this->name('platforms', $subscription->platform),
                $field('created_at') => $this->values->when($subscription->created_at),
                $field('last_used_at') => $this->values->when($subscription->last_used_at),
            ]);
        }

        if ($categories !== []) {
            $records[] = new PersonalDataRecordDTO(__('personal_data.sources.web_push.preferences_record'), [
                $field('categories') => implode(', ', array_map($this->categories->of(...), $categories)),
            ]);
        }

        return new PersonalDataExportDTO($data, $records);
    }

    protected function eraseForAccount(string $userId): PersonalDataErasureDTO
    {
        DB::transaction(static function () use ($userId): void {
            WebPushSubscriptionModel::query()->where('user_id', $userId)->delete();
            UserWebPushPreferenceModel::query()->where('user_id', $userId)->delete();
        });

        return PersonalDataErasureDTO::erased();
    }

    /** The browser families and systems of UserAgentDevice; any other value reads as another one */
    private function name(string $list, string $value): string
    {
        $key = 'personal_data.sources.web_push.'.$list.'.';

        return Lang::has($key.$value) ? __($key.$value) : __($key.'other');
    }
}
