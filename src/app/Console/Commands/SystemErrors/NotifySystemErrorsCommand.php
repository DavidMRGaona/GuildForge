<?php

declare(strict_types=1);

namespace App\Console\Commands\SystemErrors;

use App\Application\SystemErrors\Services\SystemErrorNoticesInterface;
use Illuminate\Console\Command;

/**
 * Tells whoever holds `system_errors.view` about new server errors and resolved ones that came back
 * (core#955). Scheduled every five minutes: the request or job that failed only wrote the error.
 */
final class NotifySystemErrorsCommand extends Command
{
    protected $signature = 'system-errors:notify';

    protected $description = 'Send the notices of new and returned server errors';

    public function handle(SystemErrorNoticesInterface $notices): int
    {
        $sweep = $notices->sendPending();

        $this->info('Told: '.$sweep->told.', grouped: '.$sweep->grouped.($sweep->groupedNotice ? ' (notice sent)' : ''));

        return self::SUCCESS;
    }
}
