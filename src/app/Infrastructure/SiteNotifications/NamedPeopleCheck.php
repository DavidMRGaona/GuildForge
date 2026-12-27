<?php

declare(strict_types=1);

namespace App\Infrastructure\SiteNotifications;

use App\Application\SiteNotifications\Contracts\NamedPeopleSourceInterface;
use App\Application\SiteNotifications\DTOs\NamedPeopleSweepDTO;
use App\Application\SiteNotifications\Services\NamedPeopleCheckInterface;
use App\Application\SiteNotifications\Services\NoticesNamingPeopleInterface;
use App\Domain\PersonalData\ValueObjects\PersonReference;
use App\Domain\SiteBlocks\ValueObjects\SiteBlockKey;
use App\Infrastructure\PersonalData\NamedPeople;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * An erasure forgets the notices that name somebody and commits a moment later. One stored in between
 * was not there to be forgotten. Once it is committed, either the erasure has not reached the record
 * yet, and will find the notice, or it holds the record: the shared lock waits for it, and the next
 * query sees what it left.
 *
 * One record is held at a time, with nothing else held before and nothing asked for after: it is let
 * go before the next one, and before the notices are forgotten. So it never waits in a circle with an
 * erasure, whatever the order in which it takes its records. SQLite has no row locks.
 *
 * It waits for a limited time, all the records together: a job killed while it waits would start again
 * and store the notice twice. What it could not see to the end is for sweep().
 */
final readonly class NamedPeopleCheck implements NamedPeopleCheckInterface
{
    private const int CHUNK = 500;

    /** Where the references are stored */
    private const array TABLES = ['site_notification_people', 'user_mail_digest_item_people'];

    /** What is left for each lock once the time is spent: enough for a row nobody holds */
    private const int LEAST_WAIT_MS = 100;

    private const string LOCK_NOT_AVAILABLE = '55P03';

    private DailyWarnings $warnings;

    /**
     * @param  int  $waitMs  for all the records of a notice together
     */
    public function __construct(
        private NamedPeopleSources $sources,
        private NoticesNamingPeopleInterface $notices,
        private int $waitMs = 5_000,
    ) {
        $this->warnings = new DailyWarnings(NamedPeople::WARNING_PREFIX, static fn (): Repository => Cache::store());
    }

    public function afterStoring(array $people): bool
    {
        $byType = $this->recordsByType($people);

        if ($byType === []) {
            return false;
        }

        $anybodyGone = false;

        // At once when there is no transaction to wait for
        DB::afterCommit(function () use ($byType, &$anybodyGone): void {
            $until = $this->deadline();

            foreach ($byType as $type => $records) {
                $anybodyGone = $this->check($type, $records, $until) || $anybodyGone;
            }
        });

        return $anybodyGone;
    }

    public function sweep(): NamedPeopleSweepDTO
    {
        $forgotten = 0;
        $failed = [];

        foreach ($this->sources->owners() as $module) {
            [$sources, $broken] = $this->sources->ofOwner($module);

            if ($broken) {
                $failed[] = $module;
            }

            foreach ($sources as $type => $source) {
                try {
                    $forgotten += $this->sweepType($type, $source);
                } catch (Throwable $exception) {
                    $this->warn($type, $exception);
                    $failed[] = $type;
                }
            }
        }

        return new NamedPeopleSweepDTO($forgotten, $failed);
    }

    /**
     * @param  list<PersonReference>  $records  of one type
     * @return bool whether any is nobody by now, also when their notices could not be forgotten yet
     */
    private function check(string $type, array $records, float $until): bool
    {
        $gone = [];

        try {
            [$sources] = $this->sources->ofOwner($this->moduleOf($type));
            $source = $sources[$type] ?? null;

            if (! $source instanceof NamedPeopleSourceInterface) {
                return false;
            }

            foreach ($records as $record) {
                try {
                    $gone = [...$gone, ...$this->goneOnceFree($source, $record, $until)];
                } catch (Throwable $exception) {
                    $this->warn($type, $exception);
                }
            }

            $this->forget($gone, $until);
        } catch (Throwable $exception) {
            $this->warn($type, $exception);
        }

        return $gone !== [];
    }

    /**
     * An erasure under way is not waited for: the next time sees it.
     */
    private function sweepType(string $type, NamedPeopleSourceInterface $source): int
    {
        $forgotten = 0;
        $after = '';

        do {
            /** @var list<string> $stored */
            $stored = $this->storedAfter($type, $after);
            // The `_` of a type matches any character in a LIKE: another type may have come along
            $ofType = array_values(array_filter($stored, static fn (string $reference): bool => str_starts_with($reference, $type.':')));
            $records = array_map(static fn (string $reference): PersonReference => PersonReference::of($type, substr($reference, strlen($type) + 1)), $ofType);

            $gone = $records === [] ? [] : $this->gone($source, $records);
            $this->forget($gone, $this->deadline());
            $forgotten += count($gone);

            $after = $stored === [] ? $after : $stored[count($stored) - 1];
        } while (count($stored) === self::CHUNK);

        return $forgotten;
    }

    /**
     * @return list<PersonReference> the record, when it is nobody once whoever was writing on it ended
     */
    private function goneOnceFree(NamedPeopleSourceInterface $source, PersonReference $record, float $until): array
    {
        return DB::transaction(function () use ($source, $record, $until): array {
            $this->waitUntil($until);
            DB::table($source->table())->where('id', $record->id())->sharedLock()->value('id');

            return $this->gone($source, [$record]);
        });
    }

    /**
     * @param  list<PersonReference>  $records
     * @return list<PersonReference> those that are nobody by now
     */
    private function gone(NamedPeopleSourceInterface $source, array $records): array
    {
        $byId = [];

        foreach ($records as $record) {
            $byId[(string) $record->id()] = $record;
        }

        $somebody = $source->stillSomebody(array_map(strval(...), array_keys($byId)));

        // Anything may come from a module: only an id asked for counts
        return array_values(array_diff_key($byId, array_flip(array_map(strtolower(...), $somebody))));
    }

    /**
     * @param  list<PersonReference>  $gone
     */
    private function forget(array $gone, float $until): void
    {
        if ($gone === []) {
            return;
        }

        DB::transaction(function () use ($gone, $until): void {
            $this->waitUntil($until);
            $this->notices->forget($gone);
        });
    }

    private function deadline(): float
    {
        return microtime(true) + $this->waitMs / 1000;
    }

    /** For the locks of the transaction it is called in */
    private function waitUntil(float $until): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            $left = max(self::LEAST_WAIT_MS, (int) (($until - microtime(true)) * 1000));
            DB::statement("SET LOCAL lock_timeout = '".$left."ms'");
        }
    }

    /**
     * @param  list<PersonReference>  $people
     * @return array<string, list<PersonReference>> records of modules, without accounts
     */
    private function recordsByType(array $people): array
    {
        $byType = [];

        foreach ($people as $person) {
            $type = $person->type();

            if ($type !== null && $type !== PersonReference::ACCOUNT) {
                $byType[$type][] = $person;
            }
        }

        ksort($byType, SORT_STRING);

        return $byType;
    }

    /**
     * @return list<string>
     */
    private function storedAfter(string $type, string $after): array
    {
        $references = static fn (string $table): Builder => DB::table($table)
            ->select('reference')
            ->where('reference', 'like', $type.':%')
            ->where('reference', '>', $after);

        /** @var list<string> $stored */
        $stored = $references(self::TABLES[0])
            ->union($references(self::TABLES[1]))
            ->orderBy('reference')
            ->limit(self::CHUNK)
            ->pluck('reference')
            ->all();

        return $stored;
    }

    /**
     * Once a day each: a source that always fails would tell it for every recipient. Never whom it was
     * about, nor the message of the exception, which may say it.
     */
    private function warn(string $type, Throwable $exception): void
    {
        $reason = $exception instanceof QueryException && $exception->getCode() === self::LOCK_NOT_AVAILABLE ? 'still_held' : 'failed';

        $this->warnings->warn(
            'check|'.$type.'|'.$reason.'|'.$exception::class,
            'Whether somebody a notice names was erased meanwhile could not be checked; it is asked again every hour.',
            ['module' => $this->moduleOf($type), 'type' => $type, 'reason' => $reason, 'exception' => $exception::class],
        );
    }

    private function moduleOf(string $type): string
    {
        return (string) SiteBlockKey::tryFrom($type)?->owner();
    }
}
