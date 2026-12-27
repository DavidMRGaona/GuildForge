<?php

declare(strict_types=1);

namespace Tests\Support\Filament\GlobalSearch;

use App\Filament\Support\PanelNavigationGroup;

/**
 * In the same menu group as WarehouseZoneFixtureResource, under another entry
 */
final class ShowcaseZoneFixtureResource extends SameNameFixtureResource
{
    protected static ?string $slug = 'showcase-zones';

    // Its own copy: Filament keeps one shared by every resource that does not declare it
    protected static ?int $globalSearchSort = null;

    public static function getNavigationGroup(): string
    {
        return PanelNavigationGroup::Association->getLabel();
    }

    public static function getNavigationParentItem(): string
    {
        return 'Escaparate';
    }

    protected static function foundTitle(): string
    {
        return 'Zzq zona del escaparate';
    }
}
