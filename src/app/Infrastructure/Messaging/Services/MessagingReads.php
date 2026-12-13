<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use Illuminate\Support\Facades\DB;

/**
 * The read mark of each reader of a conversation (`messaging_reads`). A mark only goes up: an older
 * page opened late never makes read entries unread again.
 */
final class MessagingReads
{
    public function markRead(string $conversationId, string $userId, int $through): void
    {
        DB::table('messaging_reads')->insertOrIgnore([
            'conversation_id' => $conversationId,
            'user_id' => $userId,
            'read_through' => 0,
        ]);

        DB::table('messaging_reads')
            ->where('conversation_id', $conversationId)
            ->where('user_id', $userId)
            ->where('read_through', '<', $through)
            ->update(['read_through' => $through]);
    }

    public function readThrough(string $conversationId, string $userId): int
    {
        return (int) DB::table('messaging_reads')
            ->where('conversation_id', $conversationId)
            ->where('user_id', $userId)
            ->value('read_through');
    }

    public function forget(string $conversationId, string $userId): void
    {
        DB::table('messaging_reads')
            ->where('conversation_id', $conversationId)
            ->where('user_id', $userId)
            ->delete();
    }

    public function forgetUser(string $userId): void
    {
        DB::table('messaging_reads')->where('user_id', $userId)->delete();
    }
}
