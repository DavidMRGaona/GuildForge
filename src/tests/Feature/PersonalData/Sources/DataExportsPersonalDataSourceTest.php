<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Sources;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\PersonalData\Exports\DataExportStatus;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\PersonalDataExportModel;
use App\Infrastructure\PersonalData\Exports\DataExportFiles;
use App\Infrastructure\PersonalData\Sources\DataExportsPersonalDataSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceContractTests;
use Tests\TestCase;

final class DataExportsPersonalDataSourceTest extends TestCase
{
    use PersonalDataSourceContractTests;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(DataExportFiles::DISK);
    }

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(DataExportsPersonalDataSource::class);
    }

    protected function personalDataSourceOwner(): string
    {
        return 'core';
    }

    protected function personalDataTables(): array
    {
        return ['personal_data_exports'];
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $file = Str::random(40).'.zip';
        Storage::disk(DataExportFiles::DISK)->put($file, 'zip');
        PersonalDataExportModel::query()->create(['user_id' => $subject->userId(), 'status' => DataExportStatus::Ready, 'requested_at' => now(), 'ready_at' => now(), 'expires_at' => now()->addWeek(), 'file' => $file]);
    }

    public function test_it_never_hands_over_where_the_copy_is(): void
    {
        $person = PersonalDataPerson::make();
        $subject = $this->personalDataAccountSubject($person);
        $this->seedPersonalData($subject, $person);
        $export = PersonalDataExportModel::query()->sole();

        $handed = (string) json_encode($this->personalDataSource()->exportFor($subject));

        $this->assertStringNotContainsString((string) $export->file, $handed);
        $this->assertStringNotContainsString($export->id, $handed);
    }

    public function test_the_file_goes_only_once_the_erasure_commits(): void
    {
        $person = PersonalDataPerson::make();
        $subject = $this->personalDataAccountSubject($person);
        $this->seedPersonalData($subject, $person);
        $file = (string) PersonalDataExportModel::query()->sole()->file;

        try {
            DB::transaction(function () use ($subject): void {
                $this->personalDataSource()->eraseFor($subject);

                throw new RuntimeException('another source failed');
            });
        } catch (RuntimeException) {
        }
        $this->assertSame(1, PersonalDataExportModel::query()->count());
        Storage::disk(DataExportFiles::DISK)->assertExists($file);

        $this->personalDataSource()->eraseFor($subject);
        Storage::disk(DataExportFiles::DISK)->assertMissing($file);
    }
}
