<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Support\Facades\DB;

/**
 * Two people at once, on one connection: runs the change of the other one right after the account's row is
 * taken (AccountRowLock), as if it had been committed just before. Whatever was read earlier is out of date
 * then, and code that takes no lock never sees the change.
 */
trait ActsOnceAnAccountIsHeld
{
    private function onceAnAccountIsHeld(Closure $change): void
    {
        $connection = DB::connection();

        // SQLite has no row locks and compiles them to nothing: make the lock visible there
        if ($connection->getDriverName() === 'sqlite') {
            $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
            {
                protected function compileLock(Builder $query, $value): string
                {
                    return is_string($value) ? ' /* '.$value.' */' : '';
                }
            });
        }

        $done = false;
        DB::listen(static function (QueryExecuted $query) use (&$done, $change): void {
            if (! $done && str_contains($query->sql, 'for no key update')) {
                $done = true;
                $change();
            }
        });
    }
}
