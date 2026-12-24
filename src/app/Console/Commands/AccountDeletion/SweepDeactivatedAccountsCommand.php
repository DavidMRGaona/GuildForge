<?php

declare(strict_types=1);

namespace App\Console\Commands\AccountDeletion;

use App\Application\AccountDeletion\Services\DeactivatedAccountsInterface;
use Illuminate\Console\Command;

/**
 * Tells the administration of the accounts it deactivated long ago and anonymizes the ones already told of
 * whose period has ended (core#1265). Scheduled daily.
 */
final class SweepDeactivatedAccountsCommand extends Command
{
    protected $signature = 'accounts:sweep-deactivated';

    protected $description = 'Tell of the deactivated accounts about to be anonymized and anonymize the ones already told of whose period has ended';

    public function handle(DeactivatedAccountsInterface $accounts): int
    {
        $sweep = $accounts->sweep();

        $this->info(sprintf('Told of: %d, not told of: %d, anonymized: %d, failed: %d', $sweep->told, $sweep->notTold, $sweep->anonymized, $sweep->failed));

        // Tried again tomorrow, and the administration already knows
        return self::SUCCESS;
    }
}
