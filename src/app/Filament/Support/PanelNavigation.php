<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Filament\Navigation\NavigationItem;
use Filament\Navigation\NavigationManager;
use Illuminate\Contracts\Support\Htmlable;

/**
 * The panel's menu. Filament leaves out an entry whose parent entry is not in the menu, so a page
 * the viewer may open was missing when the one it hangs from is closed to them (game-tables#439).
 * Here such an entry stands on its own in its group, in the place its sort gives it.
 *
 * Only entries Filament would show under their parent are touched: the pages closed to the viewer
 * never get this far, and hidden entries stay hidden.
 */
final class PanelNavigation extends NavigationManager
{
    /**
     * @return array<NavigationItem>
     */
    public function getNavigationItems(): array
    {
        $items = parent::getNavigationItems();
        $parents = $this->namesOfPossibleParents($items);

        return array_map(static function (NavigationItem $item) use ($parents): NavigationItem {
            $parent = $item->getParentItem() ?? '';

            return $parent === '' || isset($parents[serialize($item->getGroup())][$parent])
                ? $item
                : (clone $item)->parentItem(null);
        }, $items);
    }

    /**
     * What an entry may name as its parent, by group: the keys and labels, as Filament compares
     * them, of the visible entries that hang from no other. Filament draws two levels only.
     *
     * @param  array<NavigationItem>  $items
     * @return array<string, array<string, true>>
     */
    private function namesOfPossibleParents(array $items): array
    {
        $names = [];

        foreach ($items as $item) {
            if (($item->getParentItem() ?? '') !== '' || ! $item->isVisible()) {
                continue;
            }

            $group = serialize($item->getGroup());
            $label = $item->getLabel();

            $names[$group][$item->getKey()] = true;
            $names[$group][$label instanceof Htmlable ? $label->toHtml() : $label] = true;
        }

        return $names;
    }
}
