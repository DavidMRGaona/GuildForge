<?php

declare(strict_types=1);

namespace App\Console\Commands\SiteNotifications;

use App\Application\SiteNotifications\Services\NamedPeopleCheckInterface;
use Illuminate\Console\Command;

/**
 * Forgets the notices, and the lines waiting for the daily digest, that name a record of a module
 * nobody is behind any more (core#1216). Each one is checked as it is stored; this is for a check that
 * failed or never came to be made.
 *
 * A module that cannot answer is not a failure of the command: it would be a server error every hour
 * that does not say which module it is. The daily warning in the log does.
 */
final class RecheckNamedPeopleCommand extends Command
{
    protected $signature = 'site-notifications:recheck-people';

    protected $description = 'Forget the notices that name somebody a module erased while they were being stored';

    public function handle(NamedPeopleCheckInterface $people): int
    {
        $swept = $people->sweep();
        $this->info('People forgotten: '.$swept->forgotten);

        if ($swept->failed !== []) {
            $this->warn('Could not be asked, the log says why: '.implode(', ', $swept->failed));
        }

        return self::SUCCESS;
    }
}
