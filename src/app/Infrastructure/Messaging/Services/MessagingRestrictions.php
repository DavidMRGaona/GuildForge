<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Domain\Messaging\MessagingRules;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingRestrictionModel;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Private messages withdrawn from an account for a while (core#906). Checked by ConversationAccess
 * and RecipientRule, so every write is covered at once: free and context conversations, opening and
 * writing. The account keeps reading.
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
        $until = MessagingRestrictionModel::query()
            ->where('user_id', strtolower($userId))
            ->where('until', '>', Carbon::now())
            ->max('until');

        return $until === null ? null : Carbon::parse($until);
    }

    public function restrict(string $userId, int $days, ?string $by, ?string $reason): Carbon
    {
        if ($days < MessagingRules::RESTRICTION_MIN_DAYS || $days > MessagingRules::RESTRICTION_MAX_DAYS) {
            throw new InvalidArgumentException('Private messages are withdrawn for 1 to 90 days.');
        }

        $until = Carbon::now()->addDays($days);
        MessagingRestrictionModel::query()->create([
            'user_id' => strtolower($userId),
            'until' => $until,
            'by' => $by,
            'reason' => $reason === null || trim($reason) === '' ? null : mb_substr(trim($reason), 0, MessagingRules::REPORT_NOTE_MAX_LENGTH),
            'created_at' => Carbon::now(),
        ]);

        return $until;
    }

    public function forget(string $userId): void
    {
        MessagingRestrictionModel::query()->where('user_id', strtolower($userId))->delete();
    }
}
