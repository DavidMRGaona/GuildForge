<?php

declare(strict_types=1);

namespace Tests\Support\SiteNotifications;

use App\Domain\PersonalData\ValueObjects\PersonReference;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * Whether an erasure had written on a record, or locked it, by the time it forgot the notices that name
 * it (AssertsNamedPeople). It looks at the row and not only at the queries: a cascade from its table or
 * its tournament takes it with no query of its own, and an update may match no row at all.
 *
 * SQLite has no row locks nor says so in the query: there, only what is written counts.
 */
final class RecordWatch
{
    /** Null while nothing forgot the notices */
    public ?bool $heldWhenForgotten = null;

    private bool $locked = false;

    private bool $written = false;

    private bool $watching = true;

    /** @var array<string, mixed>|null */
    private readonly ?array $before;

    public function __construct(private readonly string $table, private readonly PersonReference $person)
    {
        $this->before = $this->row();
        DB::listen(function (QueryExecuted $query): void {
            if ($this->watching) {
                // Its own queries are not the erasure's
                $this->watching = false;
                $this->see($query);
                $this->watching = $this->heldWhenForgotten === null;
            }
        });
    }

    public function stop(): void
    {
        $this->watching = false;
    }

    private function see(QueryExecuted $query): void
    {
        $table = '"'.preg_quote($this->table, '/').'"';

        if (preg_match('/^select .* from '.$table.'.* for (?:no key )?update/is', $query->sql) === 1) {
            $this->locked = true;
        } elseif (! $this->onPostgres() && preg_match('/^update '.$table.'/i', $query->sql) === 1) {
            // Values left as they were count too, as they do on PostgreSQL
            $this->written = $this->written || (int) DB::scalar('select changes()') > 0;
        } elseif (str_starts_with($query->sql, 'delete') && in_array($this->person->value(), $query->bindings, true)) {
            $this->heldWhenForgotten = $this->held();
        }
    }

    private function held(): bool
    {
        $now = $this->row();

        if ($now === null || $this->written) {
            return true;
        }

        // A lock leaves its mark on the row, but so does a foreign key: only with a query that locks
        $mark = $now['row_lock'] ?? null;
        $lockMoved = $mark !== ($this->before['row_lock'] ?? null);
        $before = $this->before ?? [];
        unset($now['row_lock'], $before['row_lock']);

        return $now !== $before || ($this->locked && $lockMoved);
    }

    /**
     * On PostgreSQL with its place in the table, which any update moves, and who has it locked.
     *
     * @return array<string, mixed>|null
     */
    private function row(): ?array
    {
        $row = DB::table($this->table)
            ->where('id', $this->person->id())
            ->selectRaw($this->onPostgres() ? '*, ctid::text as row_place, xmax::text as row_lock' : '*')
            ->first();

        return $row === null ? null : (array) $row;
    }

    private function onPostgres(): bool
    {
        return DB::connection()->getDriverName() === 'pgsql';
    }
}
