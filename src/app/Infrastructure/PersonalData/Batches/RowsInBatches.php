<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Batches;

use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * The rows of a query a batch at a time, by a date and the id (core#1093), for sources that implement
 * ExportsPersonalDataInBatches. Each batch goes on from the last row of the one before, never by offset, so
 * no row is skipped or given twice because others came or went meanwhile. Rows without the date come last:
 * a comparison with NULL is never true, so walking them with the rest would lose them.
 */
final class RowsInBatches
{
    /** Rows read at once: enough to be fast, few enough for the longest texts people write */
    public const int SIZE = 200;

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query  without an order of its own; the key must be selected, and the date
     * @param  string  $date  column of the date, in the model's table
     * @return Generator<int, Collection<int, TModel>>
     */
    public static function of(Builder $query, string $date, int $size = self::SIZE): Generator
    {
        if ($size < 1 || $query->getQuery()->orders !== null) {
            throw new LogicException('Rows are walked in batches of at least one, in their own order.');
        }

        $id = $query->getModel()->getKeyName();

        yield from self::walk($query->clone()->whereNotNull($date), [$date, $id], $size);
        yield from self::walk($query->clone()->whereNull($date), [$id], $size);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  non-empty-list<string>  $columns  that order the rows, the last one unique
     * @return Generator<int, Collection<int, TModel>>
     */
    private static function walk(Builder $query, array $columns, int $size): Generator
    {
        $last = null;

        do {
            $next = $query->clone()->limit($size);

            foreach ($columns as $column) {
                $next->orderBy($column);
            }

            $batch = ($last instanceof Model ? self::after($next, $columns, $last) : $next)->get();
            $last = $batch->last();
            $isLast = $batch->count() < $size;

            if ($batch->isNotEmpty()) {
                yield $batch;
            }

            unset($batch);
        } while (! $isLast);
    }

    /**
     * After that row: its values as they are stored, not as the model reads them.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  non-empty-list<string>  $columns
     * @return Builder<TModel>
     */
    private static function after(Builder $query, array $columns, Model $last): Builder
    {
        $column = array_shift($columns);
        $value = $last->getRawOriginal($column);

        return $columns === []
            ? $query->where($column, '>', $value)
            : $query->where(static fn (Builder $query): Builder => $query
                ->where($column, '>', $value)
                ->orWhere(static fn (Builder $query): Builder => self::after($query->where($column, $value), $columns, $last)));
    }
}
