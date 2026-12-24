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
 * proposals. Run by hand once. It changes nothing while any request holds a value it cannot tell from
 * a text (its module is not running, or offers no fields until it has a space or a game profile):
 * emptying it would lose what was asked for, for good. Not scheduled for that same reason.
 */
final class ForgetProposalRequestTextsCommand extends Command
{
    protected $signature = 'proposals:forget-request-texts
        {--dry-run : Only count the requests that would be emptied}
        {--retired=* : Key of a request that will never be recognised again; everything in it but a yes or no may be emptied}';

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

        $unrecognised = array_diff_key($texts->unrecognisedIn(clone $events), array_flip(array_filter((array) $this->option('retired'))));

        if ($unrecognised !== []) {
            $this->error('Nothing was changed. These requests hold values that cannot be told from a text, and emptying them would lose what was asked for:');

            foreach ($unrecognised as $key => $names) {
                $this->line('  '.$key.': '.implode(', ', $names));
            }

            $this->line('Enable their modules and give them back what their fields need (a space, a game profile). Only for what is gone for good: --retired=<key>.');

            return self::FAILURE;
        }

        $forgotten = $texts->forget($events, $dryRun);
        $this->info(($dryRun ? 'Would empty: ' : 'Emptied: ').$forgotten);

        return self::SUCCESS;
    }
}
