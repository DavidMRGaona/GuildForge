<?php

declare(strict_types=1);

namespace App\Console\Commands\Messaging;

use App\Domain\Messaging\Enums\ConversationStatus;
use App\Domain\Messaging\MessagingRules;
use App\Infrastructure\Messaging\Services\ConversationService;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingConversationModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingReportModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingRestrictionModel;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Closed conversations (a module's request accepted or rejected, core#905) go 180 days after they
 * were closed, with their entries, reads, notices and mutes; resolved reports and withdrawals that
 * ended go after the same time (core#906).
 */
final class PruneMessagesCommand extends Command
{
    protected $signature = 'messages:prune';

    protected $description = 'Delete private conversations closed more than 180 days ago';

    public function handle(ConversationService $conversations): int
    {
        $pruned = 0;
        MessagingConversationModel::query()
            ->where('status', ConversationStatus::Closed->value)
            ->where('closed_at', '<', Carbon::now()->subDays(MessagingRules::CLOSED_RETENTION_DAYS))
            ->chunkById(100, function ($rows) use ($conversations, &$pruned): void {
                foreach ($rows as $row) {
                    $conversations->delete($row);
                    $pruned++;
                }
            });

        // Resolved reports and withdrawals that ended, after the same time (core#906)
        $before = Carbon::now()->subDays(MessagingRules::REPORT_RETENTION_DAYS);
        $reports = MessagingReportModel::query()->whereNotNull('resolution')->where('resolved_at', '<', $before)->delete();
        $restrictions = MessagingRestrictionModel::query()->where('until', '<', $before)->orWhere('ended_at', '<', $before)->delete();

        $this->info('Pruned: '.$pruned.' conversations, '.$reports.' reports, '.$restrictions.' withdrawals');

        return self::SUCCESS;
    }
}
