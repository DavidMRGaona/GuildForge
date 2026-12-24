<?php

declare(strict_types=1);

namespace App\Console\Commands\PersonalData;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use App\Infrastructure\Persistence\Eloquent\Models\PersonalDataRequestModel;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * What the administration did with people's data leaves the log after the period set on «Privacidad»
 * (core#1059). While it cannot be read, nothing goes.
 */
final class PruneDataRequestsCommand extends Command
{
    protected $signature = 'personal-data:prune-requests';

    protected $description = 'Delete the entries of personal data requests answered longer ago than they are kept';

    public function handle(RetentionPolicyInterface $retention): int
    {
        try {
            $period = $retention->period(RetentionPeriodKey::DataRequests);
        } catch (RetentionPolicyUnavailableException) {
            // Already warned about by the reader, once a day
            $this->warn('The retention period could not be read: nothing was deleted.');

            return self::SUCCESS;
        }

        if (! $period instanceof RetentionPeriod) {
            return self::SUCCESS;
        }

        $deleted = PersonalDataRequestModel::query()->where('created_at', '<', $period->before(now()->toImmutable()))->delete();

        if ($deleted > 0) {
            Log::info('Personal data requests pruned', ['deleted' => $deleted]);
        }

        $this->info("Pruned: {$deleted} entries");

        return self::SUCCESS;
    }
}
