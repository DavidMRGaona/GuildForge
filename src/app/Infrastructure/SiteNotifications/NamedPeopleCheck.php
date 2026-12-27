<?php

declare(strict_types=1);

namespace App\Infrastructure\SiteNotifications;

use App\Application\SiteNotifications\Contracts\NamedPeopleSourceInterface;
use App\Application\SiteNotifications\DTOs\NamedPeopleSweepDTO;
use App\Application\SiteNotifications\Services\NamedPeopleCheckInterface;
use App\Application\SiteNotifications\Services\NoticesNamingPeopleInterface;
use App\Domain\PersonalData\ValueObjects\PersonReference;
use App\Domain\SiteBlocks\ValueObjects\SiteBlockKey;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * An erasure forgets the notices that name somebody and commits a moment later. One stored in between
 * was not there to be forgotten. Once it is committed, either the erasure has not reached the record
 * yet, and will find the notice, or it holds the record: the shared lock waits for it, and the next
 * query sees what it left.
 *
 * Only rows of one type are held at a time, by id, with nothing else held before and nothing asked for
 * after: the notices are forgotten once they are let go. So it never waits in a circle with an erasure,
 * which takes the account, then the record and then the notices. SQLite has no row locks.
 */
final readonly class NamedPeopleCheck implements NamedPeopleCheckInterface
{
    private const int CHUNK = 500;

    /** Where the references are stored */
    private const array TABLES = ['site_notification_people', 'user_mail_digest_item_people'];

    public function __construct(
        private NamedPeopleSources $sources,
        private NoticesNamingPeopleInterface $notices,
    ) {}

    public function afterStoring(array $people): bool
    {
        $byType = $this->recordsByType($people);

        if ($byType === []) {
            return false;
        }

        $anybodyGone = false;

        // At once when there is no transaction to wait for
        DB::afterCommit(function () use ($byType, &$anybodyGone): void {
            foreach ($byType as $type => $records) {
                $anybodyGone = $this->check($type, $records) || $anybodyGone;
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
                    $this->logFailure($type, $exception);
                    $failed[] = $type;
                }
            }
        }

        return new NamedPeopleSweepDTO($forgotten, $failed);
    }

    /**
     * @param  list<PersonReference>  $records  of one type
     * @return bool whether any is nobody by now
     */
    private function check(string $type, array $records): bool
    {
        try {
            [$sources] = $this->sources->ofOwner((string) SiteBlockKey::tryFrom($type)?->owner());
            $source = $sources[$type] ?? null;

            if (! $source instanceof NamedPeopleSourceInterface) {
                return false;
            }

            return $this->forgetWhoIsGone($source, $records, wait: true) > 0;
        } catch (Throwable $exception) {
            $this->logFailure($type, $exception);

            return false;
        }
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

            if ($records !== []) {
                $forgotten += $this->forgetWhoIsGone($source, $records, wait: false);
            }

            $after = $stored === [] ? $after : $stored[count($stored) - 1];
        } while (count($stored) === self::CHUNK);

        return $forgotten;
    }

    /**
     * @param  list<PersonReference>  $records
     * @return int how many are nobody by now
     */
    private function forgetWhoIsGone(NamedPeopleSourceInterface $source, array $records, bool $wait): int
    {
        $byId = [];

        foreach ($records as $record) {
            $byId[(string) $record->id()] = $record;
        }

        $ids = array_map(strval(...), array_keys($byId));
        $somebody = $wait
            ? DB::transaction(static function () use ($source, $ids): array {
                DB::table($source->table())->whereIn('id', $ids)->orderBy('id')->sharedLock()->pluck('id');

                return $source->stillSomebody($ids);
            })
            : $source->stillSomebody($ids);

        // Anything may come from a module: only an id asked for counts
        $gone = array_values(array_diff_key($byId, array_flip(array_map(strtolower(...), $somebody))));

        if ($gone !== []) {
            $this->notices->forget($gone);
        }

        return count($gone);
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
     * The type and the class alone: never whom it was about, nor the message, which may say it.
     */
    private function logFailure(string $type, Throwable $exception): void
    {
        Log::warning('Whether somebody a notice names was erased meanwhile could not be checked; it is asked again within the hour.', [
            'type' => $type,
            'exception' => $exception::class,
        ]);
    }
}
