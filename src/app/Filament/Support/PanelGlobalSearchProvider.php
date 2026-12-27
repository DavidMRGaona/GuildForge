<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\GlobalSearch\GlobalSearchResults;
use Filament\GlobalSearch\Providers\Contracts\GlobalSearchProvider;
use Filament\Resources\Resource as FilamentResource;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * The panel's search, grouped by page. It asks the same resources as Filament's own provider, in
 * the same order and behind the same `canGloballySearch()`, but does not extend it: Filament keeps
 * each group under its plural label, so of two pages with the same name only the last one's
 * results were left (core#1335).
 *
 * A heading is the plural label starting with a capital letter (core#978): some modules write it
 * in lower case so it reads well inside a sentence. When the viewer may search several pages with
 * that name, each heading also says where its page is in the menu: «Subvenciones (Tesorería)».
 */
final class PanelGlobalSearchProvider implements GlobalSearchProvider
{
    public function getResults(string $query): GlobalSearchResults
    {
        $resources = $this->searchableResources();
        $headings = $this->headings($resources);

        /** @var array<string, list<GlobalSearchResult>> $groups */
        $groups = [];

        foreach ($resources as $resource) {
            $found = array_values($resource::getGlobalSearchResults($query)->all());

            if ($found !== []) {
                // Pages nothing tells apart share one heading: no group ever replaces another
                $heading = $headings[$resource];
                $groups[$heading] = [...($groups[$heading] ?? []), ...$found];
            }
        }

        $results = GlobalSearchResults::make();

        foreach ($groups as $heading => $found) {
            $results->category((string) $heading, $found);
        }

        return $results;
    }

    /**
     * @return list<class-string<FilamentResource>>
     */
    private function searchableResources(): array
    {
        $resources = [];

        foreach (Filament::getResources() as $resource) {
            if (is_a($resource, FilamentResource::class, true) && $resource::canGloballySearch()) {
                $resources[] = $resource;
            }
        }

        usort(
            $resources,
            static fn (string $first, string $second): int => ($first::getGlobalSearchSort() ?? 0) <=> ($second::getGlobalSearchSort() ?? 0),
        );

        return $resources;
    }

    /**
     * Repeated names are looked for among every page the viewer may search, not only those that
     * found something, so a page keeps its heading from one search to the next. A page closed to
     * the viewer never counts: the heading of another one would give it away.
     *
     * @param  list<class-string<FilamentResource>>  $resources
     * @return array<class-string<FilamentResource>, string>
     */
    private function headings(array $resources): array
    {
        $names = [];

        foreach ($resources as $resource) {
            $names[$resource] = Str::ucfirst($resource::getPluralModelLabel());
        }

        $timesUsed = array_count_values($names);
        $headings = [];

        foreach ($names as $resource => $name) {
            $place = $timesUsed[$name] > 1 ? $this->placeInMenu($resource) : '';
            $headings[$resource] = $place === '' ? $name : "{$name} ({$place})";
        }

        return $headings;
    }

    /**
     * The menu entry the page hangs from, or its menu group when it hangs from none or the viewer
     * does not see that entry, as in the menu (PanelNavigation)
     *
     * @param  class-string<FilamentResource>  $resource
     */
    private function placeInMenu(string $resource): string
    {
        $parent = trim((string) $resource::getNavigationParentItem());
        $group = $resource::getNavigationGroup();

        if ($parent !== '' && $this->isInMenu($parent, $group)) {
            return $parent;
        }

        $label = match (true) {
            $group instanceof HasLabel => $group->getLabel(),
            $group instanceof UnitEnum => $group->name,
            default => $group,
        };

        return trim($label instanceof Htmlable ? strip_tags($label->toHtml()) : (string) $label);
    }

    /**
     * Whether the viewer sees an entry with this name in this group. Asked of the pages one by one:
     * building the menu would also count what every badge says.
     */
    private function isInMenu(string $entry, string|UnitEnum|null $group): bool
    {
        foreach ([...Filament::getResources(), ...Filament::getPages()] as $page) {
            if (PlainLabel::of($page::getNavigationLabel()) === $entry
                && $page::getNavigationGroup() === $group
                && blank($page::getCluster())
                && $page::shouldRegisterNavigation()
                && $page::canAccess()) {
                return true;
            }
        }

        foreach (Filament::getNavigationItems() as $item) {
            if (PlainLabel::of($item->getLabel()) === $entry && $item->getGroup() === $group && $item->isVisible()) {
                return true;
            }
        }

        return false;
    }
}
