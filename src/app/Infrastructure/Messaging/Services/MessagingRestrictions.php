<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Domain\Messaging\MessagingRules;
use App\Domain\Moderation\ValueObjects\DecisionReason;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingRestrictionModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Private messages withdrawn from an account for a while (core#906). Checked by ConversationAccess
 * and RecipientRule, so every write is covered at once: free and context conversations, opening and
 * writing. The account keeps reading.
 *
 * A reason given here was written for the person, who is told of it (core#1317). The ones from before were notes
 * of the moderation, without `for_person`, and are never told.
 */
final class MessagingRestrictions
{
    public function isRestricted(string $userId): bool
    {
        return $this->until($userId) instanceof Carbon;
    }

    /** When the withdrawal in force ends; null when there is none. */
    public function until(string $userId): ?Carbon
    {
        $until = $this->inForce($userId)->max('until');

        return $until === null ? null : Carbon::parse($until);
    }

    public function restrict(string $userId, int $days, ?string $by, ?DecisionReason $reason): MessagingRestrictionModel
    {
        if ($days < MessagingRules::RESTRICTION_MIN_DAYS || $days > MessagingRules::RESTRICTION_MAX_DAYS) {
            throw new InvalidArgumentException('Private messages are withdrawn for 1 to 90 days.');
        }

        return MessagingRestrictionModel::query()->create([
            'user_id' => strtolower($userId),
            'until' => Carbon::now()->addDays($days),
            'by' => $by,
            'reason' => $reason?->text,
            'for_person' => $reason instanceof DecisionReason,
            'created_at' => Carbon::now(),
        ]);
    }

    /**
     * Give private messages back before the day: every withdrawal in force ends.
     *
     * @return string|null one of the withdrawals that ended, to tell the person; null when none was in force
     */
    public function end(string $userId): ?string
    {
        $ids = $this->inForce($userId)->pluck('id')->all();
        $ended = MessagingRestrictionModel::query()->whereKey($ids)->whereNull('ended_at')->update(['ended_at' => Carbon::now()->startOfSecond()]);

        return $ended === 0 ? null : (string) $ids[0];
    }

    /**
     * The withdrawal to tell the person of, while it is in force. Written down before the notice leaves, in the
     * same step that checks it: whoever ends it meanwhile knows the person was told.
     */
    public function claimNotice(string $restrictionId, string $userId): ?MessagingRestrictionModel
    {
        $claimed = $this->inForce($userId)->whereKey($restrictionId)->where('for_person', true)->update(['told_at' => Carbon::now()]);

        return $claimed === 0 ? null : MessagingRestrictionModel::query()->find($restrictionId);
    }

    /** Whether the person was told of what ended with that withdrawal, and can write again now */
    public function endedEarlyAfterTelling(string $restrictionId, string $userId): bool
    {
        $endedAt = MessagingRestrictionModel::query()->where('user_id', strtolower($userId))->find($restrictionId)?->getRawOriginal('ended_at');

        return $endedAt !== null
            && ! $this->isRestricted($userId)
            && MessagingRestrictionModel::query()->where('user_id', strtolower($userId))->where('ended_at', $endedAt)->whereNotNull('told_at')->exists();
    }

    public function forget(string $userId): void
    {
        MessagingRestrictionModel::query()->where('user_id', strtolower($userId))->delete();
    }

    /**
     * @return Builder<MessagingRestrictionModel>
     */
    private function inForce(string $userId): Builder
    {
        return MessagingRestrictionModel::query()
            ->where('user_id', strtolower($userId))
            ->where('until', '>', Carbon::now())
            ->whereNull('ended_at');
    }
}
