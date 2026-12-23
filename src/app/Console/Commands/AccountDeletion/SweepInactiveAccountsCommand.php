<?php

declare(strict_types=1);

namespace App\Console\Commands\AccountDeletion;

use App\Application\AccountDeletion\Services\InactiveAccountsInterface;
use Illuminate\Console\Command;

/**
 * Warns the accounts nobody uses and deactivates the ones whose time has come (core#1060). Scheduled daily.
 */
final class SweepInactiveAccountsCommand extends Command
{
    protected $signature = 'accounts:sweep-inactive';

    protected $description = 'Warn the accounts nobody uses and deactivate the ones already warned whose period has ended';

    public function handle(InactiveAccountsInterface $accounts): int
    {
        $sweep = $accounts->sweep();

        $this->info(sprintf(
            'Warned: %d, not warned: %d, deactivated: %d, failed: %d, unreachable: %d, membership unknown: %d',
            $sweep->warned,
            $sweep->notWarned,
            $sweep->deactivated,
            $sweep->failed,
            $sweep->unreachable,
            $sweep->membershipUnknown,
        ));

        // Tried again tomorrow, and the administration already knows
        return self::SUCCESS;
    }
}
