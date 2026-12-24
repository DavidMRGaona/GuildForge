<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Sources;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use App\Infrastructure\Persistence\Eloquent\Models\PersonalDataRequestModel;
use App\Infrastructure\PersonalData\Requests\PersonalDataRequestLog;
use DateTimeImmutable;

/**
 * What the administration did with the person's data (core#1059). Kept after erasing everything else,
 * until its own period ends: it is what shows that the request was answered. Whoever administers also
 * gets what they did, never with whose data; those entries stay, naming an id that no longer leads to
 * anybody.
 */
final readonly class DataRequestsPersonalDataSource implements PersonalDataSourceInterface
{
    public const string KEY = 'core.data-requests';

    private const string TEXTS = 'personal_data.sources.data_requests.';

    public function __construct(
        private PersonalDataRequestLog $log,
        private RetentionPolicyInterface $retention,
        private TimezoneServiceInterface $timezone,
        private PersonalDataValues $values,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __(self::TEXTS.'label');
    }

    public function describe(): array
    {
        return array_map(
            static fn (string $category): PersonalDataCategoryDTO => new PersonalDataCategoryDTO(
                __(self::TEXTS.'categories.'.$category),
                __(self::TEXTS.'categories.'.$category.'_purpose'),
                PersonalDataLegalBasis::LegalObligation,
            ),
            ['requests', 'performed'],
        );
    }

    public function exportFor(PersonalDataSubject $subject): PersonalDataExportDTO
    {
        $userId = $subject->userId();
        $data = [];
        $records = [];
        $entries = [
            'requests' => $this->log->about($subject),
            ...($userId === null ? [] : ['performed' => PersonalDataRequestModel::query()->where('actor_id', $userId)]),
        ];

        foreach ($entries as $kind => $query) {
            foreach ($query->orderBy('created_at')->orderBy('id')->get() as $entry) {
                $data[$kind][] = ['action' => $entry->action->value, 'at' => $this->values->iso($entry->created_at)];
                $records[] = new PersonalDataRecordDTO(__(self::TEXTS.($kind === 'performed' ? 'performed_record' : 'record')), [
                    (string) __(self::TEXTS.'fields.action') => __(self::TEXTS.'actions.'.$entry->action->value),
                    (string) __(self::TEXTS.'fields.when') => $this->values->when($entry->created_at),
                ]);
            }
        }

        return $records === [] ? PersonalDataExportDTO::nothing() : new PersonalDataExportDTO($data, $records);
    }

    public function eraseFor(PersonalDataSubject $subject): PersonalDataErasureDTO
    {
        $entries = $this->log->about($subject)->lockForUpdate()->get();

        // What an administrator did stays, under an id that no longer leads to anybody
        $performed = $subject->isAccount() && PersonalDataRequestModel::query()->where('actor_id', $subject->userId())->exists();
        $gone = $performed ? PersonalDataErasureDTO::anonymized() : PersonalDataErasureDTO::erased();

        if ($entries->isEmpty()) {
            return $gone;
        }

        // Unreadable: the exception goes up and nothing of the person is erased
        $period = $this->retention->period(RetentionPeriodKey::DataRequests);

        if (! $period instanceof RetentionPeriod) {
            return PersonalDataErasureDTO::retainedIndefinitely(__(self::TEXTS.'retained'));
        }

        $today = $this->timezone->today();
        $until = null;

        foreach ($entries as $entry) {
            $day = $period->after($this->timezone->toDisplay($entry->created_at))->setTime(0, 0);

            if ($day <= $today) {
                // Its last day has come: tonight's cleaning would take it anyway
                $entry->delete();
            } else {
                $until = max($until, $day);
            }
        }

        return $until instanceof DateTimeImmutable
            ? PersonalDataErasureDTO::retainedByLaw($until, __(self::TEXTS.'retained'))
            : $gone;
    }
}
