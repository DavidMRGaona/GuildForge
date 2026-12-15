<?php

declare(strict_types=1);

namespace App\Infrastructure\SystemErrors;

use App\Application\SystemErrors\DTOs\SystemErrorNoticeDTO;
use App\Application\SystemErrors\DTOs\SystemErrorSweepDTO;
use App\Application\SystemErrors\Services\SystemErrorNoticesInterface;
use App\Application\SystemErrors\Services\SystemErrorsInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\SystemErrors\Enums\SystemErrorNotice;
use App\Domain\SystemErrors\Enums\SystemErrorStatus;
use App\Domain\SystemErrors\SystemErrorRules;
use App\Infrastructure\Authorization\Services\PermissionHolderFinder;
use App\Infrastructure\Persistence\Eloquent\Models\SystemErrorModel;
use App\Notifications\SystemErrors\ManySystemErrorsNotification;
use App\Notifications\SystemErrors\SystemErrorNotification;
use App\Notifications\SystemErrors\SystemErrorsSummaryNotification;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use DateTimeImmutable;
use Throwable;

/**
 * Sends the server error notices from the scheduler (core#955). Each pending error is claimed with a
 * conditional update before it is told, so two sweeps never tell it twice. An error told in this hour
 * counts against SystemErrorRules::NOTICES_PER_HOUR, and so does one covered by the «many new errors»
 * notice, which goes out once an hour at most.
 */
final readonly class SystemErrorNotices implements SystemErrorNoticesInterface
{
    /** Held for an hour once the «many new errors» notice went out */
    public const string MANY_NOTICE_LOCK = 'system-errors:many-notice';

    public function __construct(
        private PermissionHolderFinder $holders,
        private Cache $cache,
        private TimezoneServiceInterface $timezone,
    ) {}

    public function sendPending(): SystemErrorSweepDTO
    {
        $pending = SystemErrorModel::query()
            ->whereNotNull('pending_notice')
            ->orderBy('last_seen_at')
            ->orderBy('id')
            ->limit(SystemErrorRules::SWEEP_BATCH)
            ->get();
        if ($pending->isEmpty()) {
            return new SystemErrorSweepDTO(0, 0, false);
        }

        $now = $this->timezone->toStorage(Carbon::now());
        $toldThisHour = SystemErrorModel::query()->where('notified_at', '>', $now->modify('-1 hour'))->count();
        $room = max(0, SystemErrorRules::NOTICES_PER_HOUR - $toldThisHour);

        $told = 0;
        $grouped = 0;
        foreach ($pending as $error) {
            $notice = $error->pending_notice;
            if ($notice === null || ! $this->claim($error, $now)) {
                continue;
            }

            if ($told < $room) {
                $told++;
                $this->tell(new SystemErrorNotification(self::describe($error), $notice === SystemErrorNotice::Returned));
            } else {
                $grouped++;
            }
        }

        $groupedNotice = $grouped > 0 && $this->mayTellMany();
        if ($groupedNotice) {
            $this->tell(new ManySystemErrorsNotification($grouped));
        }

        return new SystemErrorSweepDTO($told, $grouped, $groupedNotice);
    }

    public function sendSummary(): int
    {
        $repeated = SystemErrorModel::query()
            ->where('status', SystemErrorStatus::Open->value)
            ->whereColumn('occurrences', '>', 'summarized_occurrences')
            ->get();

        $lines = [];
        foreach ($repeated as $error) {
            // Up to what was read: what happens meanwhile goes in the next summary
            $claimed = SystemErrorModel::query()
                ->whereKey($error->id)
                ->where('summarized_occurrences', $error->summarized_occurrences)
                ->update(['summarized_occurrences' => $error->occurrences]);
            if ($claimed === 1) {
                $lines[] = self::describe($error, $error->occurrences - $error->summarized_occurrences);
            }
        }

        if ($lines === []) {
            return 0;
        }

        usort($lines, static fn (SystemErrorNoticeDTO $a, SystemErrorNoticeDTO $b): int => [$b->times, $b->total] <=> [$a->times, $a->total]);
        $times = array_sum(array_map(static fn (SystemErrorNoticeDTO $line): int => $line->times, $lines));

        $this->tell(new SystemErrorsSummaryNotification(
            array_slice($lines, 0, SystemErrorRules::SUMMARY_LINES),
            count($lines),
            $times,
        ));

        return count($lines);
    }

    private function claim(SystemErrorModel $error, DateTimeImmutable $now): bool
    {
        return SystemErrorModel::query()
            ->whereKey($error->id)
            ->where('pending_notice', $error->pending_notice?->value)
            ->update(['pending_notice' => null, 'notified_at' => $now]) === 1;
    }

    private function mayTellMany(): bool
    {
        try {
            return $this->cache->add(self::MANY_NOTICE_LOCK, true, Carbon::now()->addHour());
        } catch (Throwable) {
            // Without the cache, one notice too many beats none
            return true;
        }
    }

    private function tell(BaseNotification $notification): void
    {
        try {
            Notification::send($this->holders->usersWhoCan(SystemErrorsInterface::PERMISSION), $notification);
        } catch (Throwable $exception) {
            Log::warning('A server error notice could not be sent.', ['exception' => $exception::class]);
        }
    }

    private static function describe(SystemErrorModel $error, int $times = 1): SystemErrorNoticeDTO
    {
        return new SystemErrorNoticeDTO($error->exception_class, $error->module, $error->file, $error->line, $times, $error->occurrences);
    }
}
