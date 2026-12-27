<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Exports;

use App\Application\PersonalData\DTOs\PersonalDataArchiveDTO;
use App\Application\PersonalData\Services\PersonalDataArchiveBuilderInterface;
use App\Domain\PersonalData\Exceptions\PersonalDataArchiveException;
use App\Domain\PersonalData\Exports\DataExportRules;
use App\Domain\PersonalData\Exports\DataExportStatus;
use App\Infrastructure\Persistence\Eloquent\Models\PersonalDataExportModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\AccountPersonalDataSubject;
use App\Infrastructure\PersonalData\AccountRowLock;
use App\Infrastructure\PersonalData\SourceReadingWatch;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Prepares a copy of somebody's data (core#1058). Carries the request's id only; whose it is and
 * whether the account is still active are read when it runs, and again, under the account's lock,
 * before handing the file over: a copy never outlives the account.
 *
 * Every attempt writes a new file and only the one that finds the request still pending keeps it, so
 * repeating it, or two workers at once, is harmless. What fails is thrown as a
 * PersonalDataArchiveException, which holds nothing of the person, to be tried again; after the last
 * attempt the request is failed (it does not count for the day) and the person told. One that dies out of
 * memory or of time throws nothing: `reading_source` says which source it was reading (core#1093).
 */
final class BuildDataExportJob implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /** Under the queue's `retry_after`, so no second worker takes it while the first is still at it */
    public int $timeout = 600;

    /** One that takes too long would again: told at once instead of after three times ten minutes */
    public bool $failOnTimeout = true;

    public function __construct(
        public readonly string $exportId,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(PersonalDataArchiveBuilderInterface $archive, DataExportFiles $files, DataExportNotices $notices, AccountPasswordMark $password, SourceReadingWatch $watch): void
    {
        $name = null;

        try {
            $export = PersonalDataExportModel::query()->find($this->exportId);

            if (! $export instanceof PersonalDataExportModel || $export->status !== DataExportStatus::Pending) {
                return;
            }

            $user = UserModel::query()->whereNull('anonymized_at')->find($export->user_id);

            if (! $user instanceof UserModel) {
                $export->delete();

                return;
            }

            $name = $files->newName();
            $path = $files->pathForNew($name);
            // Before each source, since a process that runs out of memory or of time says nothing afterwards
            $result = $watch->telling(
                fn (string $key) => $this->reading($key),
                static fn (): PersonalDataArchiveDTO => $archive->build(AccountPersonalDataSubject::of($user), $path),
            );

            if (! $result->written) {
                throw PersonalDataArchiveException::forSources($result->failedSources);
            }

            $expiresAt = $this->handOver($export, $name, $result, $files, $password);
        } catch (Throwable $exception) {
            $files->delete($name);
            // It did not die: what it says is what failed, and the source it had got to is to blame for nothing
            $this->reading(null);

            throw $exception instanceof PersonalDataArchiveException ? $exception : PersonalDataArchiveException::unexpected($exception);
        }

        if (! $expiresAt instanceof CarbonImmutable) {
            // Deactivated, anonymized, withdrawn or with a new password while it was being prepared
            $files->delete($name);

            return;
        }

        Log::info('Data export ready.', ['user_id' => $export->user_id, 'export_id' => $export->id]);
        $notices->ready($export->user_id, $export->id, $expiresAt, $result->inactiveModules, $result->undeclaredModules);
    }

    public function failed(?Throwable $exception): void
    {
        $sources = $exception instanceof PersonalDataArchiveException ? $exception->failedSources : [];
        $export = PersonalDataExportModel::query()->find($this->exportId);

        if (! $export instanceof PersonalDataExportModel) {
            return;
        }

        // Only while still pending: another worker may have just handed it over
        $given = PersonalDataExportModel::query()->whereKey($export->id)
            ->where('status', DataExportStatus::Pending)
            ->update(['status' => DataExportStatus::Failed, 'failed_sources' => json_encode($sources, JSON_THROW_ON_ERROR)]);

        if ($given === 0) {
            return;
        }

        Log::error('A data export failed.', [
            'user_id' => $export->user_id,
            'export_id' => $export->id,
            'failed_sources' => $sources,
            // Where it stopped without a word, if it did
            'reading_source' => $export->reading_source,
            'exception' => $exception instanceof Throwable ? $exception::class : null,
        ]);
        resolve(DataExportNotices::class)->failed($export->user_id);
    }

    private function reading(?string $key): void
    {
        PersonalDataExportModel::query()->whereKey($this->exportId)->where('status', DataExportStatus::Pending)->update(['reading_source' => $key]);
    }

    /**
     * Null when nobody is waiting for it any more. Earlier copies of the account go: one is enough.
     */
    private function handOver(PersonalDataExportModel $export, string $name, PersonalDataArchiveDTO $archive, DataExportFiles $files, AccountPasswordMark $password): ?CarbonImmutable
    {
        return DB::transaction(static function () use ($export, $name, $archive, $files, $password): ?CarbonImmutable {
            AccountRowLock::hold($export->user_id);
            // Read again once held: it may have left, or changed its password, meanwhile
            $user = UserModel::query()->whereNull('anonymized_at')->find($export->user_id);
            $current = PersonalDataExportModel::query()->lockForUpdate()->find($export->id);

            if (! $user instanceof UserModel || ! $current instanceof PersonalDataExportModel || $current->status !== DataExportStatus::Pending || ! $password->stillHolds($current, $user)) {
                return null;
            }

            $readyAt = CarbonImmutable::now();
            $expiresAt = $readyAt->addDays(DataExportRules::LIFETIME_DAYS);
            $current->update([
                'status' => DataExportStatus::Ready,
                'ready_at' => $readyAt,
                'expires_at' => $expiresAt,
                'file' => $name,
                'reading_source' => null,
                'inactive_modules' => $archive->inactiveModules,
                'undeclared_modules' => $archive->undeclaredModules,
            ]);

            $earlier = PersonalDataExportModel::query()->where('user_id', $user->id)->whereKeyNot($current->id)->get();
            PersonalDataExportModel::query()->whereKey($earlier->modelKeys())->delete();
            DB::afterCommit(static function () use ($earlier, $files): void {
                // A loop, not each(): that one stops at the first file the disk refuses to delete
                foreach ($earlier->pluck('file')->filter() as $file) {
                    $files->delete($file);
                }
            });

            return $expiresAt;
        });
    }
}
