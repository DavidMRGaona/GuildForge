<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Filament\GlobalSearch\GlobalSearchResults;
use Filament\GlobalSearch\Providers\DefaultGlobalSearchProvider;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Filament's search with every group title starting with a capital letter (core#978). A group is
 * titled by its resource's plural label, which some modules write in lower case so it reads well
 * inside a sentence («No hay bienes»); as a heading it would show «bienes» next to «Artículos».
 */
final class PanelGlobalSearchProvider extends DefaultGlobalSearchProvider
{
    public function getResults(string $query): ?GlobalSearchResults
    {
        $results = parent::getResults($query);

        if (! $results instanceof GlobalSearchResults) {
            return null;
        }

        /** @var array<string, list<mixed>> $groups */
        $groups = [];

        foreach ($results->getCategories() as $title => $groupResults) {
            $heading = Str::ucfirst((string) $title);
            // Two labels that differ only in their first letter share one heading
            $groups[$heading] = [...($groups[$heading] ?? []), ...$this->resultsOf($groupResults)];
        }

        $capitalised = GlobalSearchResults::make();

        foreach ($groups as $heading => $groupResults) {
            $capitalised->category($heading, $groupResults);
        }

        return $capitalised;
    }

    /**
     * @return list<mixed>
     */
    private function resultsOf(mixed $group): array
    {
        // A collection keeps its results as they are; toArray() would turn each one into an array
        if ($group instanceof Collection) {
            return array_values($group->all());
        }

        if ($group instanceof Arrayable) {
            return array_values($group->toArray());
        }

        return is_array($group) ? array_values($group) : [];
    }
}
