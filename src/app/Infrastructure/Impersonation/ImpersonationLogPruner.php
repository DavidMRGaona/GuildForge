<?php

declare(strict_types=1);

namespace App\Infrastructure\Impersonation;

use App\Application\Services\TimezoneServiceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\ImpersonationLogEntryModel;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Deletes the old impersonations of the log (core#1266), counted from the day each one ended. One without
 * an end is under way or was left open when its session expired, and nothing tells them apart but its age:
 * it counts from its start, and no session lasts the year the shortest period does.
 */
final readonly class ImpersonationLogPruner
{
    public const int BATCH = 500;

    public function __construct(
        private TimezoneServiceInterface $timezone,
    ) {}

    /** @return int how many entries were deleted */
    public function prune(DateTimeImmutable $before): int
    {
        $before = $this->timezone->toStorage($before);
        $deleted = 0;

        do {
            // By id: PostgreSQL deletes have no limit
            $ids = ImpersonationLogEntryModel::query()
                ->where('started_at', '<', $before)
                ->where(static fn (Builder $query): Builder => $query->whereNull('ended_at')->orWhere('ended_at', '<', $before))
                ->orderBy('started_at')
                ->limit(self::BATCH)
                ->pluck('id');
            $deleted += $ids->isEmpty() ? 0 : ImpersonationLogEntryModel::query()->whereKey($ids->all())->delete();
        } while ($ids->count() === self::BATCH);

        return $deleted;
    }
}
