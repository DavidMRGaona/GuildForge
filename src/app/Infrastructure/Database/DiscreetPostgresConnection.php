<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

use App\Infrastructure\Support\ExceptionMessage;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use PDO;
use PDOException;

/**
 * A query that fails is told without the values it was writing (core#1291). They end up in the log and in
 * `failed_jobs`, which no erasure of personal data reaches. `mask_bindings_in_exception_messages` takes
 * them out of the query, but PostgreSQL repeats them in its own answer.
 *
 * Done where the exception is born, so whoever catches, reports or writes it down needs to do nothing.
 */
final class DiscreetPostgresConnection extends PostgresConnection
{
    /**
     * Before any connection is made: the one that reads the storage zone comes before every provider.
     */
    public static function register(): void
    {
        Connection::resolverFor('pgsql', static fn (PDO|Closure $pdo, string $database, string $prefix, array $config): self => new self($pdo, $database, $prefix, $config));
    }

    /**
     * Around the whole attempt: Laravel has already read the message to tell whether the connection was lost.
     *
     * @param  string  $query
     * @param  array<mixed>  $bindings
     */
    protected function run($query, $bindings, Closure $callback): mixed
    {
        try {
            return parent::run($query, $bindings, $callback);
        } catch (QueryException $exception) {
            $this->leaveValuesOut($exception);

            throw $exception;
        }
    }

    private function leaveValuesOut(QueryException $exception): void
    {
        $cause = $exception->getPrevious();

        if (! $cause instanceof PDOException) {
            return;
        }

        $sqlState = $this->sqlStateOf($cause);
        $answer = $cause->getMessage();
        $clean = PostgresErrorText::withoutValues($answer, $sqlState);

        ExceptionMessage::rewrite($cause, static fn (): string => $clean);
        ExceptionMessage::rewrite($exception, static fn (string $message): string => str_replace($answer, $clean, $message));

        // Public, so whatever turns the exception into JSON writes it too
        foreach ([$cause, $exception] as $each) {
            if (is_string($each->errorInfo[2] ?? null)) {
                $each->errorInfo[2] = PostgresErrorText::withoutValues($each->errorInfo[2], $sqlState);
            }
        }
    }

    /** A connection that could not be opened has it only in its message */
    private function sqlStateOf(PDOException $exception): string
    {
        $state = $exception->errorInfo[0] ?? null;

        if (is_string($state)) {
            return $state;
        }

        return preg_match('/\ASQLSTATE\[(\w{5})\]/', $exception->getMessage(), $match) === 1 ? $match[1] : '';
    }
}
