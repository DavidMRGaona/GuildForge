<?php

declare(strict_types=1);

namespace App\Console\Commands\Privacy;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use App\Infrastructure\Authorization\Services\RoleHistoryPruner;
use App\Infrastructure\Impersonation\ImpersonationLogPruner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * The core's own records of what the administration does, the role history and the impersonations, keep
 * each entry as long as «Privacidad» says (core#1266). While that cannot be read, nothing goes; switched
 * off, neither.
 */
final class PruneInternalLogsCommand extends Command
{
    protected $signature = 'internal-logs:prune';

    protected $description = 'Delete the entries of the role history and of the impersonations older than they are kept';

    public function handle(RetentionPolicyInterface $retention, ImpersonationLogPruner $impersonations, RoleHistoryPruner $roles): int
    {
        try {
            $period = $retention->period(RetentionPeriodKey::InternalLogs);
        } catch (RetentionPolicyUnavailableException) {
            // Already warned about by the reader, once a day
            $this->warn('The retention period could not be read: nothing was deleted.');

            return self::SUCCESS;
        }

        if (! $period instanceof RetentionPeriod) {
            $this->info('The period is switched off: nothing was deleted.');

            return self::SUCCESS;
        }

        $before = $period->before(now()->toImmutable());
        $deleted = ['impersonations' => $impersonations->prune($before), 'role_entries' => $roles->prune($before)];

        if (array_sum($deleted) > 0) {
            Log::info('Internal logs pruned', $deleted);
        }

        $this->info("Pruned: {$deleted['impersonations']} impersonations and {$deleted['role_entries']} role entries");

        return self::SUCCESS;
    }
}
