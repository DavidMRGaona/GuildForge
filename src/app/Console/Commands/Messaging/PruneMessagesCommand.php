<?php

declare(strict_types=1);

namespace App\Console\Commands\Messaging;

use App\Domain\Messaging\Enums\ConversationStatus;
use App\Domain\Messaging\MessagingRules;
use App\Infrastructure\Messaging\Services\ConversationService;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingConversationModel;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Closed conversations (a module's request accepted or rejected, core#905) go 180 days after they
 * were closed, with their entries, reads, notices and mutes.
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

        $this->info('Pruned: '.$pruned);

        return self::SUCCESS;
    }
}
