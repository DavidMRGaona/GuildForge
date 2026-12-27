<?php

declare(strict_types=1);

namespace Tests\Support\SiteNotifications;

use App\Domain\PersonalData\ValueObjects\PersonReference;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Whether an erasure had written on a record, or had it locked, when it forgot the notices that name it
 * (AssertsNamedPeople). It looks at the row and not only at the queries: a cascade from its table or its
 * tournament takes it with no query of its own, and an update may match no row at all, or somebody
 * else's.
 *
 * What is written counts whether its transaction has ended or not: whoever asks next sees it. A lock
 * counts only while the erasure's own transaction has it. The one around the test would keep it to the
 * end, and on a site there is none.
 *
 * SQLite has no row locks nor says so in the query: there, only what is written counts.
 */
final class RecordWatch
{
    /** On SQLite, where a trigger notes each update of the record */
    private const string NOTES = 'record_watch';

    /** Null while nothing forgot the notices */
    public ?bool $heldWhenForgotten = null;

    private bool $watching = true;

    /** The outermost transaction that has the record locked, counted from the one around the test */
    private ?int $lockedAt = null;

    private readonly int $around;

    /** @var array<string, mixed>|null */
    private readonly ?array $before;

    public function __construct(private readonly string $table, private readonly PersonReference $person)
    {
        $this->around = DB::transactionLevel();
        $this->before = $this->row();
        $this->noteUpdates();

        DB::listen(function (QueryExecuted $query): void {
            if ($this->watching) {
                // Its own queries are not the erasure's
                $this->watching = false;
                $this->see($query);
                $this->watching = $this->heldWhenForgotten === null;
            }
        });
        Event::listen(TransactionCommitted::class, function (): void {
            if ($this->lockedAt !== null) {
                $this->lockedAt = $this->orNone(min($this->lockedAt, DB::transactionLevel()));
            }
        });
        Event::listen(TransactionRolledBack::class, function (): void {
            if ($this->lockedAt !== null && DB::transactionLevel() < $this->lockedAt) {
                $this->lockedAt = null;
            }
        });
    }

    public function stop(): void
    {
        $this->watching = false;

        if (! $this->onPostgres()) {
            DB::statement('drop trigger if exists temp.'.self::NOTES.'_update');
            DB::statement('drop table if exists temp.'.self::NOTES);
        }
    }

    private function see(QueryExecuted $query): void
    {
        if ($this->locks($query)) {
            $this->lockedAt = $this->orNone(min($this->lockedAt ?? PHP_INT_MAX, DB::transactionLevel()));
        } elseif (str_starts_with($query->sql, 'delete') && in_array($this->person->value(), $query->bindings, true)) {
            $this->heldWhenForgotten = $this->lockedAt !== null || $this->row() !== $this->before || $this->noted();
        }
    }

    /** A lock taken with no transaction of its own is let go at once */
    private function orNone(int $level): ?int
    {
        return $level > $this->around ? $level : null;
    }

    /**
     * Whether the query locks this very record: the same one, asked for its ids alone, says which it took.
     */
    private function locks(QueryExecuted $query): bool
    {
        $table = '"'.preg_quote($this->table, '/').'"';

        if (preg_match('/^select ([^?]*?) from '.$table.'(?: as ("\w+"))?(.*) for (?:no key )?update\b/is', $query->sql, $parts) !== 1) {
            return false;
        }

        $from = $parts[2] === '' ? '"'.$this->table.'"' : '"'.$this->table.'" as '.$parts[2];
        $ids = DB::select('select '.($parts[2] === '' ? '"'.$this->table.'"' : $parts[2]).'."id" as "id" from '.$from.$parts[3], $query->bindings);

        return in_array($this->person->id(), array_column($ids, 'id'), true);
    }

    /**
     * On PostgreSQL with its place in the table, which any update moves, also one that leaves it as it was.
     *
     * @return array<string, mixed>|null
     */
    private function row(): ?array
    {
        $row = DB::table($this->table)
            ->where('id', $this->person->id())
            ->selectRaw($this->onPostgres() ? '*, ctid::text as row_place' : '*')
            ->first();

        return $row === null ? null : (array) $row;
    }

    private function noteUpdates(): void
    {
        if ($this->onPostgres()) {
            return;
        }

        DB::statement('create temp table '.self::NOTES.' (noted integer)');
        DB::statement(sprintf(
            'create temp trigger %1$s_update after update on main."%2$s" when old.id = \'%3$s\' begin insert into %1$s values (1); end',
            self::NOTES,
            $this->table,
            $this->person->id(),
        ));
    }

    private function noted(): bool
    {
        return ! $this->onPostgres() && DB::table(self::NOTES)->exists();
    }

    private function onPostgres(): bool
    {
        return DB::connection()->getDriverName() === 'pgsql';
    }
}
