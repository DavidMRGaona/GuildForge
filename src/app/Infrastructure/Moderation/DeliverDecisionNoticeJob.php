<?php

declare(strict_types=1);

namespace App\Infrastructure\Moderation;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\Moderation\DecisionNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Delivers the notice of a decision by one channel. Only ids wait in the queue: the notice reads the rest now.
 * Deactivated accounts are found too, since one of the notices is about that; each notice says whom it is for.
 */
final class DeliverDecisionNoticeJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly string $userId,
        public readonly DecisionNotification $notice,
        public readonly string $channel,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 300];
    }

    public function handle(): void
    {
        UserModel::query()->withTrashed()->find($this->userId)?->notifyNow($this->notice, [$this->channel]);
    }
}
