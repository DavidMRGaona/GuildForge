<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Domain\Activity\ActivityIdentifierRule;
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
        [$blockerId, $blockedId] = [self::id($blockerId), self::id($blockedId)];
        if ($blockerId === null || $blockedId === null || $blockerId === $blockedId) {
            return;
        }

        DB::table('messaging_blocks')->insertOrIgnore([
            'blocker_user_id' => $blockerId,
            'blocked_user_id' => $blockedId,
            'created_at' => $at === null ? Carbon::now() : Carbon::instance($at)->setTimezone(config('app.timezone')),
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
        return self::ids(DB::table('messaging_blocks')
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
        $ids = self::normalised($ids);
        if ($ids === []) {
            return [];
        }

        return self::ids(DB::table('messaging_blocks')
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
        $among = self::normalised($among);
        if ($among === []) {
            return [];
        }

        return self::ids(DB::table('messaging_blocks')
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
        return self::ids(DB::table('messaging_blocks')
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

    private static function id(string $value): ?string
    {
        return ActivityIdentifierRule::userId($value);
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private static function normalised(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map(self::id(...), $ids))));
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    private static function ids(array $values): array
    {
        return array_values(array_map(static fn (mixed $id): string => (string) $id, $values));
    }
}
