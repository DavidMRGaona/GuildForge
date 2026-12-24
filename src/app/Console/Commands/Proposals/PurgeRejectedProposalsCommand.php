<?php

declare(strict_types=1);

namespace App\Console\Commands\Proposals;

use App\Application\Proposals\Services\ProposalServiceInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Deletes proposals rejected longer ago than the proposals settings keep them (90 days by
 * default), and whatever was never approved of accounts already anonymized (core#1221). Their images,
 * if nothing else uses them, and the notices about them go too. It says and logs numbers only.
 */
final class PurgeRejectedProposalsCommand extends Command
{
    protected $signature = 'proposals:purge-rejected';

    protected $description = 'Delete event and article proposals rejected longer ago than the proposals settings keep them, and unapproved ones of anonymized accounts';

    public function handle(ProposalServiceInterface $proposals): int
    {
        // First what no setting has a say in
        $ofAnonymizedAccounts = $proposals->purgeOfAnonymizedAccounts();
        $rejected = $proposals->purgeRejected();

        $this->info('Rejected: '.$rejected);
        $this->info('Of anonymized accounts: '.$ofAnonymizedAccounts);

        if ($rejected + $ofAnonymizedAccounts > 0) {
            Log::info('[Proposals] Unapproved proposals purged.', ['rejected' => $rejected, 'of_anonymized_accounts' => $ofAnonymizedAccounts]);
        }

        return self::SUCCESS;
    }
}
