<?php

declare(strict_types=1);

namespace App\Application\Messaging\Services;

use App\Application\Messaging\DTOs\ReportedCopyDTO;
use App\Domain\Messaging\Enums\ModerationOutcome;
use App\Domain\Moderation\Exceptions\InvalidDecisionReasonException;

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
     * Hide the reported message (its text goes) and resolve every open report about it. Its author, and nobody
     * else, is told with `$reason` (core#1317). Nothing to do when there is no message any more.
     *
     * @throws InvalidDecisionReasonException when the reason is blank or too long
     */
    public function hide(string $actorId, string $reportId, string $reason): ModerationOutcome;

    /** Resolve this report without doing anything. False when it is unknown or resolved already. */
    public function dismiss(string $actorId, string $reportId): bool;

    /**
     * Withdraw private messages from the reported message's author for 1 to 90 days: they read, they
     * do not write or open conversations. They are told why and until when (core#1317). Nothing to do
     * when there is no author any more.
     *
     * @throws InvalidDecisionReasonException when the reason is blank or too long
     */
    public function restrict(string $actorId, string $reportId, int $days, string $reason): ModerationOutcome;

    /** Whether the actor may withdraw messages from that account (the panel hides the action otherwise). */
    public function mayRestrict(string $actorId, string $authorId): bool;

    /**
     * Give private messages back to the reported message's author before the day (core#1317). They are told
     * when they had been told of the withdrawal. Nothing to do when nothing is withdrawn from them any more.
     */
    public function giveBack(string $actorId, string $reportId): ModerationOutcome;

    /** Whether there is something to give back to that account, and the actor may do it. */
    public function mayGiveBack(string $actorId, string $authorId): bool;
}
