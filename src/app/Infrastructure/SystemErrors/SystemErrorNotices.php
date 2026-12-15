<?php

declare(strict_types=1);

namespace App\Infrastructure\SystemErrors;

use App\Application\Services\TimezoneServiceInterface;
use App\Application\SystemErrors\DTOs\SystemErrorNoticeDTO;
use App\Application\SystemErrors\DTOs\SystemErrorSweepDTO;
use App\Application\SystemErrors\Services\SystemErrorNoticesInterface;
use App\Application\SystemErrors\Services\SystemErrorsInterface;
use App\Domain\SystemErrors\Enums\SystemErrorNotice;
use App\Domain\SystemErrors\Enums\SystemErrorStatus;
use App\Domain\SystemErrors\SystemErrorRules;
use App\Infrastructure\Authorization\Services\PermissionHolderFinder;
use App\Infrastructure\Persistence\Eloquent\Models\SystemErrorModel;
use App\Notifications\SystemErrors\ManySystemErrorsNotification;
use App\Notifications\SystemErrors\SystemErrorNotification;
use App\Notifications\SystemErrors\SystemErrorsSummaryNotification;
use DateTimeImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\Query\Expression;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Sends the server error notices from the scheduler (core#955). Each pending error is claimed with a
 * conditional update before it is told, so two sweeps never tell it twice. An error told in this hour
 * counts against SystemErrorRules::NOTICES_PER_HOUR, and so does one covered by the «many new errors»
 * notice, which goes out once an hour at most; those covered by it are named in the next daily summary.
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
            $alone = $told < $room;
            if ($notice === null || ! $this->claim($error, $now, $alone)) {
                continue;
            }

            if ($alone) {
                $told++;
                $this->tell(new SystemErrorNotification($this->describe($error), $notice === SystemErrorNotice::Returned));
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
                $lines[] = $this->describe($error, $error->occurrences - $error->summarized_occurrences);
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

    /**
     * An error covered only by the «many new errors» notice was never told on its own: the occurrence
     * that made it pending goes back to the daily summary, so it is named there.
     */
    private function claim(SystemErrorModel $error, DateTimeImmutable $now, bool $alone): bool
    {
        $claimed = ['pending_notice' => null, 'notified_at' => $now];
        if (! $alone) {
            $claimed['summarized_occurrences'] = new Expression('summarized_occurrences - 1');
        }

        return SystemErrorModel::query()
            ->whereKey($error->id)
            ->where('pending_notice', $error->pending_notice?->value)
            ->update($claimed) === 1;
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

    private function describe(SystemErrorModel $error, int $times = 1): SystemErrorNoticeDTO
    {
        return new SystemErrorNoticeDTO($error->exception_class, $error->module, $error->file, $error->line, $times, $error->occurrences, $error->origin_file, $error->origin_line);
    }
}
