<?php

declare(strict_types=1);

namespace App\Console\Commands\PersonalData;

use App\Application\PersonalData\Services\DataExportsInterface;
use Illuminate\Console\Command;

/**
 * Copies of people's data go with their file a week after they were ready (core#1058); requests whose
 * job was lost are given up, and files no request knows about are cleaned. Runs every hour, so a copy
 * never stays much longer than the mail said.
 */
final class PruneDataExportsCommand extends Command
{
    protected $signature = 'personal-data:prune-exports';

    protected $description = 'Delete expired copies of personal data and their files';

    public function handle(DataExportsInterface $exports): int
    {
        $pruned = $exports->prune();

        $this->info("Deleted {$pruned['exports']} data exports and {$pruned['files']} leftover files.");

        return self::SUCCESS;
    }
}
