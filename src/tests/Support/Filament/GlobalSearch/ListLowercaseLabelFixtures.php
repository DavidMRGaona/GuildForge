<?php

declare(strict_types=1);

namespace Tests\Support\Filament\GlobalSearch;

use Filament\Resources\Pages\ListRecords;

/**
 * The list page of LowercaseLabelFixtureResource, to read its title.
 */
final class ListLowercaseLabelFixtures extends ListRecords
{
    protected static string $resource = LowercaseLabelFixtureResource::class;
}
