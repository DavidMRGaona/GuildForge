<?php

declare(strict_types=1);

namespace Tests\Support\PersonalData;

use App\Application\PersonalData\Services\DataExportsInterface;
use App\Infrastructure\Persistence\Eloquent\Models\PersonalDataExportModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Exports\AccountPasswordMark;
use App\Infrastructure\PersonalData\Exports\DataExportFiles;
use Illuminate\Support\Facades\Storage;

/**
 * Copies of people's data on a disk of the test's own (core#1058). The queue of the tests runs jobs at
 * once, so asking for a copy leaves it ready, or failed.
 */
trait PreparesDataExports
{
    use OffersPersonalDataSources;

    protected function useDataExportsDisk(): void
    {
        Storage::fake(DataExportFiles::DISK, ['throw' => true, 'visibility' => 'private', 'directory_visibility' => 'private']);
        $this->withInactiveModules([]);
        $this->offerPersonalData(new FakePersonalDataSource('core.account'));
    }

    protected function dataExports(): DataExportsInterface
    {
        return $this->app->make(DataExportsInterface::class);
    }

    protected function readyExport(UserModel $user): PersonalDataExportModel
    {
        $this->askForCopy($user);

        return PersonalDataExportModel::query()->where('user_id', $user->id)->latest('requested_at')->firstOrFail();
    }

    /**
     * As the page does once the password is right, with no second factor to prove.
     */
    protected function askForCopy(UserModel $user): void
    {
        $this->dataExports()->request((string) $user->id, $this->passwordMark($user->fresh() ?? $user), static fn (): null => null);
    }

    protected function passwordMark(UserModel $user): string
    {
        return $this->app->make(AccountPasswordMark::class)->of($user);
    }

    /**
     * @return list<string>
     */
    protected function filesOnDisk(): array
    {
        return array_values(array_diff(scandir(Storage::disk(DataExportFiles::DISK)->path('')) ?: [], ['.', '..']));
    }
}
