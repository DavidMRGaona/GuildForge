<?php

declare(strict_types=1);

namespace App\Application\Messaging\Services;

use DateTimeImmutable;

/**
 * Blocks between accounts (core#903), for the core's private messages and for modules (the forum's
 * «Ignorar»). A block is one-way and silent: the blocked person is never told, cannot open a free
 * conversation with whoever blocked them, add them to one, or write in a free conversation they
 * share. It counts only in free conversations: in a module's conversation the module decides.
 *
 * Account ids are UUIDs, read in lower case. While impersonating, writes do nothing and reads
 * answer empty: nobody blocks or learns blocks for somebody else.
 */
interface UserBlocksInterface
{
    /**
     * Nothing happens when somebody would block themselves or is already blocked.
     */
    public function block(string $blockerId, string $blockedId, ?DateTimeImmutable $at = null): void;

    public function unblock(string $blockerId, string $blockedId): void;

    /**
     * Everybody the account blocked, latest first.
     *
     * @return list<string>
     */
    public function blockedBy(string $blockerId): array;

    /**
     * Who, among the ids given, the viewer blocked (to show «Ignorar» or «Dejar de ignorar»).
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function blockedAmong(string $viewerId, array $ids): array;

    /**
     * Who, among the ids given, blocked the account.
     *
     * @param  list<string>  $among
     * @return list<string>
     */
    public function blockersOf(string $blockedId, array $among): array;

    /**
     * Everybody who blocked the account.
     *
     * @return list<string>
     */
    public function allBlockersOf(string $blockedId): array;

    /**
     * Deletes every block the account made or received (anonymizing).
     */
    public function forget(string $accountId): void;
}
