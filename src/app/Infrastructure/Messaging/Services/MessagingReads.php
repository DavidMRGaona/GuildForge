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

    /**
     * Claim the notice of message $number for the reader (core#904): one notice until they read.
     * True only when this call claimed it: they have not read it yet, and they read everything
     * they were last told about (or were never told). One conditional statement decides, so two
     * messages arriving together never both notify.
     */
    public function claimNotice(string $conversationId, string $userId, int $number): bool
    {
        DB::table('messaging_reads')->insertOrIgnore([
            'conversation_id' => $conversationId,
            'user_id' => $userId,
            'read_through' => 0,
        ]);

        return DB::table('messaging_reads')
            ->where('conversation_id', $conversationId)
            ->where('user_id', $userId)
            ->where('read_through', '<', $number)
            ->where(static fn ($query) => $query
                ->whereNull('notified_through')
                ->orWhereColumn('notified_through', '<=', 'read_through'))
            ->update(['notified_through' => $number]) === 1;
    }

    /**
     * Give back a claim whose notice could not be sent, so the next message tells the reader:
     * only while nothing claimed after it.
     */
    public function releaseNotice(string $conversationId, string $userId, int $number, ?int $previous): void
    {
        DB::table('messaging_reads')
            ->where('conversation_id', $conversationId)
            ->where('user_id', $userId)
            ->where('notified_through', $number)
            ->update(['notified_through' => $previous]);
    }

    public function notifiedThrough(string $conversationId, string $userId): ?int
    {
        $value = DB::table('messaging_reads')
            ->where('conversation_id', $conversationId)
            ->where('user_id', $userId)
            ->value('notified_through');

        return is_numeric($value) ? (int) $value : null;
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
