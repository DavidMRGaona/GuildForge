<?php

declare(strict_types=1);

namespace App\Application\Messaging\Services;

use App\Application\Messaging\DTOs\ReportedCopyDTO;

/**
 * What the moderation does with reports of private messages (core#906), from the panel's «Mensajes
 * denunciados». It never reads a conversation: only the frozen copy. Every action is logged at
 * `info` with the actor and the report or account id only.
 */
interface MessageModerationInterface
{
    public const string PERMISSION = 'messages.moderate';

    /** The frozen copy for the moderation; null for an unknown report. */
    public function copy(string $reportId): ?ReportedCopyDTO;

    /**
     * Hide the reported message (its text goes, `$reason` is shown to its author only) and resolve
     * every open report about it. False when there is no message any more.
     */
    public function hide(string $actorId, string $reportId, string $reason): bool;

    /** Resolve this report without doing anything. False when it is unknown or resolved already. */
    public function dismiss(string $actorId, string $reportId): bool;

    /**
     * Withdraw private messages from the reported message's author for 1 to 90 days: they read, they
     * do not write or open conversations. False when there is no author any more.
     */
    public function restrict(string $actorId, string $reportId, int $days, string $reason): bool;

    /** Whether the actor may withdraw messages from that account (the panel hides the action otherwise). */
    public function mayRestrict(string $actorId, string $authorId): bool;
}
