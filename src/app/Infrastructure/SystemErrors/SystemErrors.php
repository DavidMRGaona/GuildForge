<?php

declare(strict_types=1);

namespace App\Infrastructure\SystemErrors;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Application\SystemErrors\Services\SystemErrorsInterface;
use App\Domain\SystemErrors\Enums\SystemErrorStatus;
use App\Domain\SystemErrors\SystemErrorRules;
use App\Infrastructure\Persistence\Eloquent\Models\SystemErrorModel;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Carbon;

/**
 * The panel's changes to server errors (core#955). They go through the errors' own connection, which
 * the impersonation's safety net never rolls back, so none is made while impersonating, in either mode.
 */
final readonly class SystemErrors implements SystemErrorsInterface
{
    public function __construct(
        private TimezoneServiceInterface $timezone,
        private ImpersonationContextInterface $impersonation,
    ) {}

    public function markResolved(string $id): bool
    {
        return $this->change($id, SystemErrorStatus::Resolved, [SystemErrorStatus::Open, SystemErrorStatus::Ignored]);
    }

    public function ignore(string $id): bool
    {
        return $this->change($id, SystemErrorStatus::Ignored, [SystemErrorStatus::Open, SystemErrorStatus::Resolved]);
    }

    public function reopen(string $id): bool
    {
        return $this->change($id, SystemErrorStatus::Open, [SystemErrorStatus::Resolved, SystemErrorStatus::Ignored], [
            // Its repetitions count from now on, for the daily summary
            'summarized_occurrences' => new Expression('occurrences'),
        ]);
    }

    public function prune(): int
    {
        return SystemErrorModel::query()
            ->whereIn('status', [SystemErrorStatus::Resolved->value, SystemErrorStatus::Ignored->value])
            ->where('last_seen_at', '<', $this->timezone->toStorage(Carbon::now()->subDays(SystemErrorRules::PRUNE_AFTER_DAYS)))
            ->delete();
    }

    /**
     * @param  list<SystemErrorStatus>  $from
     * @param  array<string, mixed>  $extra
     */
    private function change(string $id, SystemErrorStatus $to, array $from, array $extra = []): bool
    {
        if ($this->impersonation->isActive()) {
            return false;
        }

        return SystemErrorModel::query()
            ->whereKey($id)
            ->whereIn('status', array_map(static fn (SystemErrorStatus $status): string => $status->value, $from))
            ->update([
                ...$extra,
                'status' => $to->value,
                // Nothing left to tell about an error somebody has already dealt with
                'pending_notice' => null,
                'status_changed_at' => $this->timezone->toStorage(Carbon::now()),
            ]) === 1;
    }
}
