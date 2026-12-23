<?php

declare(strict_types=1);

namespace App\Console\Commands\Proposals;

use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Proposals\Services\ProposalRequestTexts;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * What accounts anonymized or deleted before core#1198 wrote in the module requests of their event
 * proposals. Run by hand once, with every module that takes requests running: without its module a
 * request loses what was asked for too, since nobody can tell its texts apart. Not scheduled for
 * that same reason.
 */
final class ForgetProposalRequestTextsCommand extends Command
{
    protected $signature = 'proposals:forget-request-texts {--dry-run : Only count the requests that would be emptied}';

    protected $description = 'Empty what anonymized or deleted accounts wrote in the module requests of their event proposals';

    public function handle(ProposalRequestTexts $texts): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $events = EventModel::query()
            ->includingUnsubmittedProposals()
            ->whereNotNull('proposal_status')
            ->where(fn (Builder $query) => $query
                // Deleted for good: the event no longer names them
                ->whereNull('proposed_by')
                ->orWhereIn('proposed_by', UserModel::query()->withTrashed()->whereNotNull('anonymized_at')->select('id')));

        $forgotten = $texts->forget($events, $dryRun);
        $this->info(($dryRun ? 'Would empty: ' : 'Emptied: ').$forgotten);

        return self::SUCCESS;
    }
}
