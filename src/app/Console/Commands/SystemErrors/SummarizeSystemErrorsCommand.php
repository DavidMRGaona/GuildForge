<?php

declare(strict_types=1);

namespace App\Console\Commands\SystemErrors;

use App\Application\SystemErrors\Services\SystemErrorNoticesInterface;
use Illuminate\Console\Command;

/**
 * The daily «still happening» summary of open server errors that happened again since the previous
 * one (core#955). A run that sends nothing leaves the counts for the next one.
 */
final class SummarizeSystemErrorsCommand extends Command
{
    protected $signature = 'system-errors:summarize';

    protected $description = 'Send the daily summary of server errors still happening';

    public function handle(SystemErrorNoticesInterface $notices): int
    {
        $this->info('Errors in the summary: '.$notices->sendSummary());

        return self::SUCCESS;
    }
}
