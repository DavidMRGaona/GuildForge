<?php

declare(strict_types=1);

namespace App\Infrastructure\SystemErrors;

use App\Application\Services\TimezoneServiceInterface;
use App\Application\SystemErrors\Services\SystemErrorRecorderInterface;
use App\Domain\SystemErrors\Enums\SystemErrorNotice;
use App\Domain\SystemErrors\Enums\SystemErrorStatus;
use App\Domain\SystemErrors\SystemErrorRules;
use App\Domain\SystemErrors\ValueObjects\SystemErrorFingerprint;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;
use WeakMap;

/**
 * Writes each server error into `system_errors` (core#955), one row per fingerprint, through the
 * connection of SystemErrorDatabase. A new fingerprint waits for its `new` notice; a resolved one that
 * happens again opens again and waits for its `returned` notice; an open or ignored one only counts.
 * The sweep (SystemErrorNotices) sends the notices: nothing is queued from here.
 *
 * Never throws and never reports: anything that fails leaves one warning in the log with the class of
 * what failed, never the original exception's message, and recording pauses for PAUSE_SECONDS (a
 * database that does not answer would otherwise cost every failing request another connect timeout).
 * An error raised while recording is not recorded again, and the same exception reported twice (caught,
 * reported and thrown again) counts once.
 */
final class DatabaseSystemErrorRecorder implements SystemErrorRecorderInterface
{
    private const string TABLE = 'system_errors';

    /** PostgreSQL waits for no lock longer than this: a row the request itself holds must never hang it */
    private const string LOCK_TIMEOUT = '2s';

    private const string STATEMENT_TIMEOUT = '5s';

    /** After a failure, nothing is written for this long, in any process sharing the cache */
    public const int PAUSE_SECONDS = 30;

    public const string PAUSE_KEY = 'system-errors:paused';

    private bool $recording = false;

    /** @var WeakMap<Throwable, true> */
    private WeakMap $recorded;

    public function __construct(
        private readonly SystemErrorDatabase $database,
        private readonly SystemErrorLocator $locator,
        private readonly SystemErrorContext $context,
        private readonly TimezoneServiceInterface $timezone,
        private readonly Cache $cache,
    ) {
        $this->recorded = new WeakMap;
    }

    public function reported(Throwable $exception): void
    {
        if ($this->context->isJobAttempt($exception)) {
            return;
        }

        $this->record($exception, null);
    }

    public function jobFailed(Throwable $exception, string $job): void
    {
        $this->record($exception, [SystemErrorContext::JOB, $job]);
    }

    /**
     * @param  array{0: string, 1: string}|null  $context
     */
    private function record(Throwable $exception, ?array $context): void
    {
        if ($this->recording || isset($this->recorded[$exception])) {
            return;
        }

        $this->recording = true;
        $this->recorded[$exception] = true;

        try {
            if (! $this->isPaused()) {
                $this->write($this->locator->locate($exception), $context ?? $this->context->current());
            }
        } catch (Throwable $failure) {
            $this->warn($failure);
            $this->pause();
        } finally {
            $this->recording = false;

            try {
                $this->database->release();
            } catch (Throwable) {
                // Closing a connection that never opened changes nothing
            }
        }
    }

    /**
     * @param  array{0: string, 1: string}|null  $context
     */
    private function write(SystemErrorFingerprint $fingerprint, ?array $context): void
    {
        $connection = $this->database->connection();
        $now = $this->timezone->toStorage(Carbon::now())->format('Y-m-d H:i:s');
        $contextType = $context[0] ?? null;
        $contextName = $context === null ? null : mb_substr($context[1], 0, SystemErrorRules::MAX_CONTEXT_LENGTH);

        $upsert = function (Connection $connection) use ($fingerprint, $now, $contextType, $contextName): void {

            $inserted = $connection->table(self::TABLE)->insertOrIgnore([
                'id' => (string) Str::uuid7(),
                'fingerprint' => $fingerprint->hash(),
                'exception_class' => $fingerprint->exceptionClass,
                'file' => $fingerprint->file,
                'line' => $fingerprint->line,
                'origin_file' => $fingerprint->originFile,
                'origin_line' => $fingerprint->originLine,
                'module' => $fingerprint->module,
                'context_type' => $contextType,
                'context' => $contextName,
                'occurrences' => 1,
                'summarized_occurrences' => 1,
                'status' => SystemErrorStatus::Open->value,
                'pending_notice' => SystemErrorNotice::New->value,
                'notified_at' => null,
                'first_seen_at' => $now,
                'last_seen_at' => $now,
                'status_changed_at' => null,
            ]);

            if ($inserted > 0) {
                return;
            }

            $seen = [
                'occurrences' => $connection->raw('occurrences + 1'),
                'last_seen_at' => $now,
                'context_type' => $contextType,
                'context' => $contextName,
            ];

            // A resolved error opens again, waits for its notice and counts its repetitions from here
            $reopened = $connection->table(self::TABLE)
                ->where('fingerprint', $fingerprint->hash())
                ->where('status', SystemErrorStatus::Resolved->value)
                ->update([
                    ...$seen,
                    'summarized_occurrences' => $connection->raw('occurrences + 1'),
                    'status' => SystemErrorStatus::Open->value,
                    'pending_notice' => SystemErrorNotice::Returned->value,
                    'status_changed_at' => $now,
                ]);

            if ($reopened === 0) {
                $connection->table(self::TABLE)->where('fingerprint', $fingerprint->hash())->update($seen);
            }
        };

        // The request's own connection (in-memory SQLite, tests only): no transaction of ours around
        // whatever the request has open
        if (! $this->database->isOwn()) {
            $upsert($connection);

            return;
        }

        $connection->transaction(function (Connection $connection) use ($upsert): void {
            if ($connection->getDriverName() === 'pgsql') {
                $connection->statement("SET LOCAL lock_timeout = '".self::LOCK_TIMEOUT."'");
                $connection->statement("SET LOCAL statement_timeout = '".self::STATEMENT_TIMEOUT."'");
            }

            $upsert($connection);
        });
    }

    private function isPaused(): bool
    {
        try {
            return $this->cache->has(self::PAUSE_KEY);
        } catch (Throwable) {
            // Without the cache there is no pause to honour
            return false;
        }
    }

    private function pause(): void
    {
        try {
            $this->cache->put(self::PAUSE_KEY, true, self::PAUSE_SECONDS);
        } catch (Throwable) {
            // Without the cache, every failing request tries again
        }
    }

    private function warn(Throwable $failure): void
    {
        try {
            Log::warning('A server error could not be recorded.', ['exception' => $failure::class]);
        } catch (Throwable) {
            // Not even the log: nothing else to do
        }
    }
}
