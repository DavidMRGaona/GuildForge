<?php

declare(strict_types=1);

namespace App\Console\Commands\Mail;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use App\Infrastructure\Persistence\Eloquent\Models\EmailLogModel;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Mails sent leave the log after the period set on «Privacidad» (core#1140). Whatever became of them
 * goes too: a notice of the provider that comes later finds no row and changes nothing.
 */
final class PruneMailLogCommand extends Command
{
    public const int BATCH = 500;

    protected $signature = 'mail:prune-log';

    protected $description = 'Delete the mails sent longer ago than the log keeps them';

    public function handle(RetentionPolicyInterface $retention): int
    {
        try {
            $period = $retention->period(RetentionPeriodKey::EmailLog);
        } catch (RetentionPolicyUnavailableException) {
            // Already warned about by the reader, once a day
            $this->warn('The retention period could not be read: nothing was deleted.');

            return self::SUCCESS;
        }

        if (! $period instanceof RetentionPeriod) {
            return self::SUCCESS;
        }

        $before = $period->before(now()->toImmutable());
        $deleted = 0;

        do {
            // By id: PostgreSQL deletes have no limit
            $ids = EmailLogModel::query()->where('created_at', '<', $before)->orderBy('created_at')->limit(self::BATCH)->pluck('id');
            $deleted += $ids->isEmpty() ? 0 : EmailLogModel::query()->whereKey($ids->all())->delete();
        } while ($ids->count() === self::BATCH);

        if ($deleted > 0) {
            Log::info('Mail log pruned', ['deleted' => $deleted]);
        }

        $this->info("Pruned: {$deleted} mails");

        return self::SUCCESS;
    }
}
