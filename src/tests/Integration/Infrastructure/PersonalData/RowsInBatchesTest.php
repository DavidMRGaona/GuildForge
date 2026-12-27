<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\PersonalData;

use App\Infrastructure\Persistence\Eloquent\Models\EmailLogModel;
use App\Infrastructure\PersonalData\Batches\RowsInBatches;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

/**
 * Rows walked by a date and the id (core#1093): none lost, none twice, whatever they share or lack.
 */
final class RowsInBatchesTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_rows_of_the_same_second_are_neither_lost_nor_given_twice(): void
    {
        $ids = [];
        // More of one second than fit in a batch, on both sides of its edges
        foreach (['2026-01-01 10:00:00' => 3, '2026-01-01 10:00:01' => 8, '2026-01-02 09:00:00' => 2] as $second => $rows) {
            $ofSecond = array_map(fn (): string => $this->row($second), range(1, $rows));
            sort($ofSecond);
            array_push($ids, ...$ofSecond);
        }

        foreach ([1, 2, 3, 13, 50] as $size) {
            $this->assertSame($ids, $this->walked($size), "In batches of {$size}.");
        }
    }

    /** A comparison with NULL is never true: walked with the rest they would vanish from the copy */
    public function test_rows_without_the_date_come_too(): void
    {
        $dated = $this->row('2026-01-01 10:00:00');
        $undated = array_map(fn (): string => $this->row(null), range(1, 5));
        sort($undated);

        $this->assertSame([$dated, ...$undated], $this->walked(2));
    }

    public function test_what_comes_or_goes_meanwhile_moves_nothing_else(): void
    {
        $ids = array_map(fn (int $second): string => $this->row('2026-01-01 10:00:0'.$second), range(1, 6));
        $given = [];

        foreach (RowsInBatches::of(EmailLogModel::query(), 'created_at', 2) as $index => $batch) {
            array_push($given, ...$batch->modelKeys());

            if ($index === 0) {
                // By offset, the third row would be skipped by the deletion, or the second one repeated
                EmailLogModel::query()->whereKey($ids[0])->delete();
                $this->row('2025-01-01 10:00:00');
            }
        }

        $this->assertSame($ids, $given);
    }

    /** The cursor is added to the conditions: loose, it would narrow only the last one and never end */
    public function test_a_query_with_a_loose_or_ends_and_gives_only_its_rows(): void
    {
        $ids = array_map(fn (int $second): string => $this->row('2026-01-01 10:00:0'.$second), range(1, 6));
        EmailLogModel::query()->whereKey($ids[5])->update(['recipient' => 'otra@example.org']);
        EmailLogModel::query()->whereKey($ids[0])->update(['recipient' => 'luis@example.org']);
        $given = [];

        foreach (RowsInBatches::of(EmailLogModel::query()->where('recipient', 'ana@example.org')->orWhere('recipient', 'luis@example.org'), 'created_at', 2) as $index => $batch) {
            $this->assertLessThan(4, $index, 'It never ends.');
            array_push($given, ...$batch->modelKeys());
        }

        $this->assertSame(array_slice($ids, 0, 5), $given);
    }

    public function test_a_query_that_would_not_give_every_row_is_refused(): void
    {
        $this->row('2026-01-01 10:00:00');

        foreach ([EmailLogModel::query()->limit(1), EmailLogModel::query()->select('id')] as $query) {
            try {
                iterator_to_array(RowsInBatches::of($query, 'created_at', 1));
                $this->fail('Rows would be lost without a word.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_query_with_no_rows_gives_no_batch(): void
    {
        $this->assertSame([], $this->walked(2));
    }

    public function test_a_query_with_another_order_is_refused(): void
    {
        $this->expectException(LogicException::class);

        iterator_to_array(RowsInBatches::of(EmailLogModel::query()->orderBy('subject'), 'created_at'));
    }

    private function row(?string $createdAt): string
    {
        $id = (string) Str::uuid();
        DB::table('email_logs')->insert(['id' => $id, 'recipient' => 'ana@example.org', 'status' => 'sent', 'created_at' => $createdAt]);

        return $id;
    }

    /**
     * @return list<string>
     */
    private function walked(int $size): array
    {
        $ids = [];

        foreach (RowsInBatches::of(EmailLogModel::query(), 'created_at', $size) as $batch) {
            $this->assertLessThanOrEqual($size, $batch->count());

            foreach ($batch as $row) {
                $ids[] = $row->id;
            }
        }

        return $ids;
    }
}
