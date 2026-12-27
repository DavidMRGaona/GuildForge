<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament;

use Filament\Tables\Contracts\HasTable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Livewire\ComponentHook;

/**
 * A list of the panel never stays on an empty page while others have rows (core#1347). Once the
 * last row of its last page goes, Filament stays there and says that there is nothing. Here the
 * list goes to the last page with rows, whatever took the row away: an action, a filter, or
 * somebody else. Registered for every Livewire component, so the pages, relation managers and
 * widgets of modules are covered without doing anything.
 *
 * It runs when the list is about to be drawn, never when only a dialog is. The rows it reads are
 * those the table draws, which Filament keeps, so only a list that moves reads them again. Simple
 * pagination, the one of table widgets, does not say which page is the last: its rows are counted,
 * only once a page came empty. Cursor pages have no number, and are left as they are.
 */
final class KeepTablesOnAPageWithRows extends ComponentHook
{
    public function render(): void
    {
        $list = $this->component;

        if (! $list instanceof HasTable
            || ! method_exists($list, 'setPage')
            || ! method_exists($list, 'flushCachedTableRecords')
            // Filament draws a dialog on its own through this same hook, with the list left as it is
            || $list->shouldSkipRender()
            || ! $list->isTableLoaded()
            || ! $list->getTable()->isPaginated()
            || (int) $list->getTablePage() <= 1) {
            return;
        }

        $rows = $list->getTableRecords();

        $lastPage = match (true) {
            $rows instanceof LengthAwarePaginator => $rows->lastPage(),
            $rows instanceof Paginator && $rows->isEmpty() => $this->lastPageOf($list, $rows->perPage()),
            default => null,
        };

        if ($lastPage !== null && $lastPage < $list->getTablePage()) {
            $list->setPage($lastPage);
            $list->flushCachedTableRecords();
        }
    }

    /**
     * Rows that do not come from a query cannot be counted: the first page is the one sure to have some
     */
    private function lastPageOf(HasTable $list, int $perPage): int
    {
        $rows = $list->getTable()->hasQuery()
            ? (int) $list->getFilteredTableQuery()?->toBase()->getCountForPagination()
            : 0;

        return max(1, (int) ceil($rows / max(1, $perPage)));
    }
}
