<?php

declare(strict_types=1);

namespace App\Infrastructure\Moderation;

use App\Notifications\Moderation\DecisionNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Throwable;

/**
 * Sends somebody the notice of a decision about them, once it is saved. One job per channel, put in the queue
 * all at once: either every one waits or none does, and each is tried again on its own, so a mail that fails
 * never repeats the bell.
 */
final readonly class DecisionNotices
{
    /**
     * Call it after the commit. What was decided stands whatever happens here.
     *
     * @return bool false when nobody will be told
     */
    public function tell(string $userId, DecisionNotification $notice): bool
    {
        try {
            Queue::bulk(array_map(
                static fn (string $channel): DeliverDecisionNoticeJob => new DeliverDecisionNoticeJob($userId, $notice, $channel),
                $notice->via(),
            ));

            return true;
        } catch (Throwable $exception) {
            Log::error('Somebody could not be told of a decision about them.', [
                'user_id' => $userId,
                'notice' => class_basename($notice),
                'exception' => $exception::class,
            ]);

            return false;
        }
    }
}
