<?php

declare(strict_types=1);

namespace App\Console\Commands\AccountDeletion;

use App\Application\AccountDeletion\Services\DueAccountDeletionsInterface;
use Illuminate\Console\Command;

/**
 * Anonymizes the accounts whose grace period ended and reminds the administration of modules that
 * would keep their data (core#1057). Scheduled daily.
 */
final class CompleteAccountDeletionsCommand extends Command
{
    protected $signature = 'accounts:complete-deletions';

    protected $description = 'Anonymize the accounts whose deletion grace period has ended';

    public function handle(DueAccountDeletionsInterface $due): int
    {
        $sweep = $due->complete();
        $reminded = $due->remindOfInactiveModules();

        $this->info('Completed: '.$sweep->completed.', failed: '.$sweep->failed.', reminded about: '.$reminded);

        // Tried again tomorrow, and the administration already knows
        return self::SUCCESS;
    }
}
