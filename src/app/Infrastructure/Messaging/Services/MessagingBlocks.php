<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Domain\Activity\ActivityIdentifierRule;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The `messaging_blocks` table, as the core's own rules read it. Modules go through
 * UserBlocksInterface (UserBlocks), which also stays out of the way while impersonating.
 */
final class MessagingBlocks
{
    public function block(string $blockerId, string $blockedId, ?DateTimeImmutable $at = null): void
    {
        [$blockerId, $blockedId] = [$this->id($blockerId), $this->id($blockedId)];
        if ($blockerId === null || $blockedId === null || $blockerId === $blockedId) {
            return;
        }

        // An id with no account behind would break the foreign key and, on PostgreSQL, the caller's
        // whole transaction: nothing to block then. Bots are never blocked either (the scope)
        if (UserModel::withTrashed()->whereKey([$blockerId, $blockedId])->count() !== 2) {
            return;
        }

        DB::table('messaging_blocks')->insertOrIgnore([
            'blocker_user_id' => $blockerId,
            'blocked_user_id' => $blockedId,
            'created_at' => $at instanceof DateTimeImmutable ? Carbon::instance($at)->setTimezone(config('app.timezone')) : Carbon::now(),
        ]);
    }

    public function unblock(string $blockerId, string $blockedId): void
    {
        DB::table('messaging_blocks')
            ->where('blocker_user_id', strtolower($blockerId))
            ->where('blocked_user_id', strtolower($blockedId))
            ->delete();
    }

    /**
     * @return list<string>
     */
    public function blockedBy(string $blockerId): array
    {
        return $this->ids(DB::table('messaging_blocks')
            ->where('blocker_user_id', strtolower($blockerId))
            ->orderByDesc('created_at')
            ->pluck('blocked_user_id')
            ->all());
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function blockedAmong(string $viewerId, array $ids): array
    {
        $ids = $this->normalised($ids);
        if ($ids === []) {
            return [];
        }

        return $this->ids(DB::table('messaging_blocks')
            ->where('blocker_user_id', strtolower($viewerId))
            ->whereIn('blocked_user_id', $ids)
            ->pluck('blocked_user_id')
            ->all());
    }

    /**
     * @param  list<string>  $among
     * @return list<string>
     */
    public function blockersOf(string $blockedId, array $among): array
    {
        $among = $this->normalised($among);
        if ($among === []) {
            return [];
        }

        return $this->ids(DB::table('messaging_blocks')
            ->where('blocked_user_id', strtolower($blockedId))
            ->whereIn('blocker_user_id', $among)
            ->pluck('blocker_user_id')
            ->all());
    }

    /**
     * @return list<string>
     */
    public function allBlockersOf(string $blockedId): array
    {
        return $this->ids(DB::table('messaging_blocks')
            ->where('blocked_user_id', strtolower($blockedId))
            ->pluck('blocker_user_id')
            ->all());
    }

    public function forget(string $accountId): void
    {
        $accountId = strtolower($accountId);
        DB::table('messaging_blocks')
            ->where('blocker_user_id', $accountId)
            ->orWhere('blocked_user_id', $accountId)
            ->delete();
    }

    private function id(string $value): ?string
    {
        return ActivityIdentifierRule::userId($value);
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function normalised(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map($this->id(...), $ids))));
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    private function ids(array $values): array
    {
        return array_values(array_map(static fn (mixed $id): string => (string) $id, $values));
    }
}
