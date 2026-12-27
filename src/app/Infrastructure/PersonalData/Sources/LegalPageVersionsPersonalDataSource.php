<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Sources;

use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionCoveringModel;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;

/**
 * The legal pages a person saved, the versions they covered a datum in, and when (core#1286), never the text. The history names an account id and
 * nothing else, and it stays: it is how the association proves what a page said on a day. Once the account is
 * anonymized the id leads to nobody. Erasing answers Anonymized.
 */
final class LegalPageVersionsPersonalDataSource extends AccountScopedPersonalDataSource
{
    private const string TEXTS = 'personal_data.sources.legal_page_versions.';

    public function __construct(private readonly PersonalDataValues $values, private readonly TimezoneServiceInterface $timezone) {}

    public function key(): string
    {
        return 'core.legal-page-versions';
    }

    public function label(): string
    {
        return __(self::TEXTS.'label');
    }

    public function describe(): array
    {
        return [
            new PersonalDataCategoryDTO(
                __(self::TEXTS.'categories.saved'),
                __(self::TEXTS.'categories.saved_purpose'),
                PersonalDataLegalBasis::LegitimateInterests,
            ),
            new PersonalDataCategoryDTO(
                __(self::TEXTS.'categories.covered'),
                __(self::TEXTS.'categories.covered_purpose'),
                PersonalDataLegalBasis::LegitimateInterests,
            ),
        ];
    }

    protected function exportForAccount(string $userId): PersonalDataExportDTO
    {
        $data = [];
        $records = [];

        foreach (LegalPageVersionModel::query()->select(['id', 'page', 'reason', 'created_at'])->where('changed_by', $userId)->orderBy('created_at')->orderBy('id')->get() as $version) {
            $data[] = ['page' => $version->page, 'reason' => $version->reason, 'at' => $this->values->iso($version->created_at)];
            $records[] = new PersonalDataRecordDTO(__(self::TEXTS.'record'), [
                (string) __(self::TEXTS.'fields.page') => (string) __('personal_data.sources.legal_page_versions.pages.'.$version->page),
                (string) __(self::TEXTS.'fields.reason') => (string) __(self::TEXTS.'reasons.'.$version->reason),
                (string) __(self::TEXTS.'fields.when') => $this->values->when($version->created_at),
            ]);
        }

        foreach (LegalPageVersionCoveringModel::query()->with('version:id,page')->where('covered_by', $userId)->orderBy('covered_at')->orderBy('id')->get() as $covering) {
            // Only the day is kept: an hour would be made up
            $data[] = ['page' => $covering->version->page, 'reason' => 'covered', 'at' => $this->timezone->format($covering->covered_at, 'Y-m-d')];
            $records[] = new PersonalDataRecordDTO(__(self::TEXTS.'record_covered'), [
                (string) __(self::TEXTS.'fields.page') => (string) __(self::TEXTS.'pages.'.$covering->version->page),
                (string) __(self::TEXTS.'fields.when') => $this->timezone->format($covering->covered_at, 'd/m/Y'),
            ]);
        }

        return $records === [] ? PersonalDataExportDTO::nothing() : new PersonalDataExportDTO(['versions' => $data], $records);
    }

    /**
     * The history stays as it is: it names an id alone. Who covered a datum goes, the day it was covered stays.
     */
    protected function eraseForAccount(string $userId): PersonalDataErasureDTO
    {
        LegalPageVersionCoveringModel::query()->where('covered_by', $userId)->update(['covered_by' => null]);

        return PersonalDataErasureDTO::anonymized();
    }
}
