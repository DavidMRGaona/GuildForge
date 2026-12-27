<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Filament\Tables\Contracts\HasTable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\ComponentHook;

/**
 * A list of the panel never stays on an empty page while others have rows (core#1347). Once the
 * last row of its last page goes, Filament stays there and says that there is nothing. Here the
 * list goes to the last page with rows, whatever took the row away: an action, a filter, or
 * somebody else. Registered for every Livewire component, so the pages, relation managers and
 * widgets of modules are covered without doing anything.
 *
 * It runs when the list is about to be drawn, never when only a dialog is. The rows it reads are
 * those the table draws, which Filament keeps, so only a list that moves reads them again.
 * Simple and cursor pagination do not know which page is the last, and are left as they are.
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

        if ($rows instanceof LengthAwarePaginator && $rows->currentPage() > $rows->lastPage()) {
            $list->setPage($rows->lastPage());
            $list->flushCachedTableRecords();
        }
    }
}
