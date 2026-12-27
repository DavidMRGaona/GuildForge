<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Exports;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\PersonalData\DTOs\DataExportCopyDTO;
use App\Application\PersonalData\DTOs\DataExportFailuresDTO;
use App\Application\PersonalData\DTOs\DataExportFileDTO;
use App\Application\PersonalData\DTOs\DataExportStateDTO;
use App\Application\PersonalData\Services\DataExportsInterface;
use App\Domain\PersonalData\Exceptions\DataExportRefusedException;
use App\Domain\PersonalData\Exports\DataExportRefusal;
use App\Domain\PersonalData\Exports\DataExportRules;
use App\Domain\PersonalData\Exports\DataExportStatus;
use App\Infrastructure\Persistence\Eloquent\Models\PersonalDataExportModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\AccountRowLock;
use Closure;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The requests, their rows in `personal_data_exports` and their files (core#1058). Whoever changes them
 * holds the `users` row first (AccountRowLock): two requests at once, or a copy finishing while the account is being
 * deactivated, wait for each other. Files are deleted after the commit, and whatever the disk refuses
 * waits for the hourly cleaning. Logs carry ids only.
 */
final readonly class DataExports implements DataExportsInterface
{
    public function __construct(
        private DataExportFiles $files,
        private DataExportNotices $notices,
        private ImpersonationContextInterface $impersonation,
        private AccountPasswordMark $password,
    ) {}

    public function request(string $userId, #[\SensitiveParameter] string $passwordMark, Closure $proveSecondFactor): void
    {
        if ($this->impersonation->isActive()) {
            throw DataExportRefusedException::because(DataExportRefusal::Impersonating);
        }

        $exportId = DB::transaction(function () use ($userId, $passwordMark, $proveSecondFactor): string {
            AccountRowLock::hold($userId);
            $user = UserModel::query()->find($userId);

            if (! $user instanceof UserModel || $user->anonymized_at !== null) {
                throw DataExportRefusedException::because(DataExportRefusal::Unavailable);
            }

            if (! $this->password->isOf($user, $passwordMark)) {
                throw DataExportRefusedException::because(DataExportRefusal::PasswordChanged);
            }

            $availableAt = $this->nextRequestAt($userId);

            if ($availableAt instanceof DateTimeImmutable) {
                throw DataExportRefusedException::tooSoon($availableAt);
            }

            // `users` is held and it takes `user_two_factor`: the order of every change (no deadlocks)
            $proveSecondFactor();

            return PersonalDataExportModel::query()->create([
                'user_id' => $userId,
                'status' => DataExportStatus::Pending,
                'requested_at' => now(),
                'password_mark' => $passwordMark,
            ])->id;
        });

        // Before the work, in the queue too: whoever did not ask must read it before there is anything to
        // download, not once the copy is ready
        $this->notices->requested($userId);

        try {
            BuildDataExportJob::dispatch($exportId);
        } catch (Throwable $exception) {
            // Not queued. A queue that runs jobs at once gets here too when the job fails, which has
            // already marked the request as failed and told the person
            if ($this->giveUp($exportId)) {
                Log::error('A data export could not be queued.', ['user_id' => $userId, 'exception' => $exception::class]);
                // The first mail promised a copy
                $this->notices->failed($userId);

                throw DataExportRefusedException::because(DataExportRefusal::Unavailable);
            }
        }

        Log::info('Data export requested.', ['user_id' => $userId, 'export_id' => $exportId]);
    }

    public function nextRequestAt(string $userId): ?DateTimeImmutable
    {
        $recent = PersonalDataExportModel::query()
            ->where('user_id', $userId)
            ->whereIn('status', [DataExportStatus::Pending, DataExportStatus::Ready, DataExportStatus::Withdrawn])
            ->where('requested_at', '>', now()->subHours(DataExportRules::INTERVAL_HOURS))
            ->orderByDesc('requested_at')
            ->get();

        foreach ($recent as $export) {
            if (! $this->lostItsFile($export)) {
                return $export->requested_at->copy()->addHours(DataExportRules::INTERVAL_HOURS)->toDateTimeImmutable();
            }
        }

        return null;
    }

    public function stateFor(string $userId): ?DataExportStateDTO
    {
        if ($this->impersonation->isActive()) {
            return null;
        }

        $exports = PersonalDataExportModel::query()
            ->where('user_id', $userId)
            ->orderByDesc('requested_at')
            ->orderByDesc('id')
            ->get()
            ->reject(fn (PersonalDataExportModel $export): bool => $this->hasExpired($export));
        $user = $exports->isEmpty() ? null : UserModel::query()->find($userId);
        $last = $exports->first();
        $copy = $exports->first(fn (PersonalDataExportModel $export): bool => $export->status === DataExportStatus::Ready
            && $this->password->stillHolds($export, $user)
            && $this->files->exists($export->file));
        $fileGone = $last instanceof PersonalDataExportModel && $this->lostItsFile($last);

        return new DataExportStateDTO(
            // The same as once it is withdrawn, when that could not be done yet
            status: $last instanceof PersonalDataExportModel && ! $fileGone && $this->isOutdated($last, $user) ? DataExportStatus::Withdrawn : $last?->status,
            requestedAt: $last?->requested_at->toDateTimeImmutable(),
            fileGone: $fileGone,
            availableAt: $this->nextRequestAt($userId),
            copy: $copy?->ready_at instanceof Carbon && $copy->expires_at instanceof Carbon ? new DataExportCopyDTO(
                $copy->id,
                $copy->ready_at->toDateTimeImmutable(),
                $copy->expires_at->toDateTimeImmutable(),
                $copy->inactive_modules ?? [],
                $copy->undeclared_modules ?? [],
            ) : null,
        );
    }

    public function open(string $userId, string $exportId): ?DataExportFileDTO
    {
        if ($this->impersonation->isActive() || ! Str::isUuid($exportId)) {
            return null;
        }

        $export = PersonalDataExportModel::query()
            ->whereKey(strtolower($exportId))
            ->where('user_id', $userId)
            ->where('status', DataExportStatus::Ready)
            ->first();

        if (! $export instanceof PersonalDataExportModel || $this->hasExpired($export) || ! $export->ready_at instanceof Carbon
            || ! $this->password->stillHolds($export, UserModel::query()->find($userId))) {
            return null;
        }

        $stream = $this->files->open($export->file);
        $bytes = $stream === null ? 0 : (int) (fstat($stream)['size'] ?? 0);

        Log::info($stream === null ? 'The file of a data export is gone.' : 'Data export downloaded.', ['user_id' => $userId, 'export_id' => $export->id]);

        return new DataExportFileDTO($stream, $bytes, $export->ready_at->toDateTimeImmutable());
    }

    public function withdraw(string $userId): void
    {
        DB::transaction(function () use ($userId): void {
            // The account first, like every other change (delete())
            AccountRowLock::hold($userId);
            $user = UserModel::query()->withTrashed()->find($userId);
            $exports = PersonalDataExportModel::query()
                ->where('user_id', $userId)
                ->whereIn('status', [DataExportStatus::Pending, DataExportStatus::Ready])
                ->lockForUpdate()
                ->get()
                // One that lost its file was never handed over: withdrawn, it would count for the day
                ->filter(fn (PersonalDataExportModel $export): bool => $this->isOutdated($export, $user) && ! $this->lostItsFile($export));
            PersonalDataExportModel::query()->whereKey($exports->modelKeys())
                ->update(['status' => DataExportStatus::Withdrawn, 'file' => null, 'expires_at' => null]);
            $this->deleteAfterCommit($exports);
        });
    }

    public function forget(string $userId): void
    {
        $this->delete($userId);
    }

    public function prune(): array
    {
        $now = Carbon::now();
        // Before giving up: one asked for with another password is nobody's failure
        $this->withdrawOutdated();
        $this->giveUpAbandoned($now);

        $expired = PersonalDataExportModel::query()
            ->where('expires_at', '<=', $now)
            // Failed ones wait the same for the administration to see which source fails
            ->orWhere(static fn ($query) => $query
                ->whereIn('status', [DataExportStatus::Failed, DataExportStatus::Withdrawn])
                ->where('requested_at', '<=', $now->copy()->subDays(DataExportRules::LIFETIME_DAYS)))
            // Of an account no longer active, when deleting them with it failed
            ->orWhereNotIn('user_id', UserModel::query()->whereNull('anonymized_at')->select('id'))
            ->get(['id', 'user_id']);
        $deleted = 0;
        foreach ($expired->groupBy('user_id') as $userId => $exports) {
            $deleted += $this->delete((string) $userId, array_values($exports->modelKeys()));
        }

        $this->files->restrict();
        /** @var list<string> $known */
        $known = PersonalDataExportModel::query()->whereNotNull('file')->pluck('file')->all();

        return [
            'exports' => $deleted,
            'files' => $this->files->deleteUnknown($known, $now->copy()->subMinutes(DataExportRules::ORPHAN_AFTER_MINUTES)),
        ];
    }

    public function recentFailures(): ?DataExportFailuresDTO
    {
        $failed = PersonalDataExportModel::query()
            ->where('status', DataExportStatus::Failed)
            ->orderByDesc('requested_at')
            ->get(['id', 'requested_at', 'failed_sources', 'reading_source']);
        $last = $failed->first();

        if (! $last instanceof PersonalDataExportModel) {
            return null;
        }

        /** @var list<string> $sources */
        $sources = $failed->pluck('failed_sources')->flatten()->filter()->unique()->sort()->values()->all();
        /** @var list<string> $stoppedAt */
        $stoppedAt = $failed->pluck('reading_source')->filter()->unique()->sort()->values()->all();
        // The day is that of what is told, not of another failure that has nothing to do with it
        $last = match (true) {
            $sources !== [] => $failed->first(static fn (PersonalDataExportModel $export): bool => ($export->failed_sources ?? []) !== []),
            $stoppedAt !== [] => $failed->first(static fn (PersonalDataExportModel $export): bool => $export->reading_source !== null),
            default => $last,
        } ?? $last;

        return new DataExportFailuresDTO($last->requested_at->toDateTimeImmutable(), $sources, $stoppedAt);
    }

    /**
     * Never handed over, so it does not count for the day.
     */
    private function lostItsFile(PersonalDataExportModel $export): bool
    {
        return $export->status === DataExportStatus::Ready && ! $this->files->exists($export->file);
    }

    private function isOutdated(PersonalDataExportModel $export, ?UserModel $user): bool
    {
        return in_array($export->status, [DataExportStatus::Pending, DataExportStatus::Ready], true)
            && ! $this->password->stillHolds($export, $user);
    }

    /**
     * What a new password could not take away when it changed.
     */
    private function withdrawOutdated(): void
    {
        $open = PersonalDataExportModel::query()->whereIn('status', [DataExportStatus::Pending, DataExportStatus::Ready])->get();
        $users = UserModel::query()->whereKey($open->pluck('user_id')->unique()->all())->get()->keyBy('id');

        foreach ($open->groupBy('user_id') as $userId => $exports) {
            $user = $users->get((string) $userId);
            // An account no longer active is not here: its copies are deleted, not withdrawn
            if ($user instanceof UserModel && $exports->contains(fn (PersonalDataExportModel $export): bool => $this->isOutdated($export, $user))) {
                $this->withdraw((string) $userId);
            }
        }
    }

    private function hasExpired(PersonalDataExportModel $export): bool
    {
        return $export->expires_at instanceof Carbon && $export->expires_at->isPast();
    }

    /**
     * Requests whose job never came back (a queue emptied, for example): without this the person would
     * wait for a mail that never comes.
     */
    private function giveUpAbandoned(Carbon $now): void
    {
        $abandoned = PersonalDataExportModel::query()
            ->where('status', DataExportStatus::Pending)
            ->where('requested_at', '<=', $now->copy()->subHours(DataExportRules::ABANDONED_AFTER_HOURS))
            ->get();

        foreach ($abandoned as $export) {
            if ($this->giveUp($export->id)) {
                Log::warning('A data export was given up: its job never finished.', ['user_id' => $export->user_id, 'export_id' => $export->id]);
                $this->notices->failed($export->user_id);
            }
        }
    }

    /**
     * Failed with no source to blame, so it does not count for the day; false when it was not pending any more.
     */
    private function giveUp(string $exportId): bool
    {
        return PersonalDataExportModel::query()->whereKey($exportId)
            ->where('status', DataExportStatus::Pending)
            ->update(['status' => DataExportStatus::Failed, 'failed_sources' => '[]']) > 0;
    }

    /**
     * The account first, as the job does when it hands a copy over: read before waiting for it, a request
     * would not say yet which file it has, and the file would stay. The other way round, a deadlock.
     *
     * @param  list<string>|null  $exportIds  only these; null for every one of the account
     * @return int how many went
     */
    private function delete(string $userId, ?array $exportIds = null): int
    {
        return DB::transaction(function () use ($userId, $exportIds): int {
            AccountRowLock::hold($userId);

            $exports = PersonalDataExportModel::query()
                ->where('user_id', $userId)
                ->when($exportIds !== null, static fn ($query) => $query->whereKey($exportIds))
                ->lockForUpdate()
                ->get();
            PersonalDataExportModel::query()->whereKey($exports->modelKeys())->delete();

            $this->deleteAfterCommit($exports);

            return $exports->count();
        });
    }

    /**
     * After the commit: rolled back, the rows would point at files already gone.
     *
     * @param  Collection<int, PersonalDataExportModel>  $exports
     */
    private function deleteAfterCommit(Collection $exports): void
    {
        $files = $exports->pluck('file')->filter()->all();
        DB::afterCommit(function () use ($files): void {
            foreach ($files as $file) {
                $this->files->delete($file);
            }
        });
    }
}
