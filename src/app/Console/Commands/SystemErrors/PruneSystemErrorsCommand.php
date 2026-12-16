<?php

declare(strict_types=1);

namespace App\Console\Commands\SystemErrors;

use App\Application\SystemErrors\Services\SystemErrorsInterface;
use App\Domain\SystemErrors\SystemErrorRules;
use Illuminate\Console\Command;

/**
 * Resolved or ignored server errors not seen for SystemErrorRules::PRUNE_AFTER_DAYS go (core#955).
 * Open ones stay, however old.
 */
final class PruneSystemErrorsCommand extends Command
{
    protected $signature = 'system-errors:prune';

    protected $description = 'Delete resolved or ignored server errors not seen for 90 days';

    public function handle(SystemErrorsInterface $errors): int
    {
        $this->info('Pruned: '.$errors->prune().' errors (not seen for '.SystemErrorRules::PRUNE_AFTER_DAYS.' days)');

        return self::SUCCESS;
    }
}
