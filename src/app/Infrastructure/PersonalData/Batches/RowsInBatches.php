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
 *
 * The date must never change once the row exists (`created_at`): a row whose date moves forward while they
 * are walked would come twice, and one whose date moves back, not at all.
 */
final class RowsInBatches
{
    /** Rows read at once: enough to be fast, few enough for the longest texts people write */
    public const int SIZE = 200;

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query  with no order nor limit of its own; the key must be selected, and the date
     * @param  string  $date  column of a date that never changes, in the model's table
     * @return Generator<int, Collection<int, TModel>>
     */
    public static function of(Builder $query, string $date, int $size = self::SIZE): Generator
    {
        $base = $query->getQuery();

        if ($size < 1 || $base->orders !== null || $base->limit !== null || $base->offset !== null) {
            throw new LogicException('Rows are walked in batches of at least one, all of them and in their own order.');
        }

        $query = self::grouped($query);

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
     * Its conditions in brackets: with an `orWhere` left loose, whatever is added next would narrow only the
     * last one, and the rows of the others would come again and again.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private static function grouped(Builder $query): Builder
    {
        $query = $query->clone();
        $base = $query->getQuery();
        $conditions = $base->forNestedWhere();
        $conditions->wheres = $base->wheres;
        $conditions->setBindings($base->getRawBindings()['where']);
        $base->wheres = [];
        $base->setBindings([]);
        $base->addNestedWhereQuery($conditions);

        return $query;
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
        $value = $last->getRawOriginal($column) ?? throw new LogicException('Rows are walked by columns that are selected.');

        return $columns === []
            ? $query->where($column, '>', $value)
            : $query->where(static fn (Builder $query): Builder => $query
                ->where($column, '>', $value)
                ->orWhere(static fn (Builder $query): Builder => self::after($query->where($column, $value), $columns, $last)));
    }
}
