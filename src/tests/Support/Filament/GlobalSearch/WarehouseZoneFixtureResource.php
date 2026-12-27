<?php

declare(strict_types=1);

namespace Tests\Support\Filament\GlobalSearch;

use App\Filament\Support\PanelNavigationGroup;

/**
 * Hangs from the entry «Almacén» of the association group
 */
final class WarehouseZoneFixtureResource extends SameNameFixtureResource
{
    protected static ?string $slug = 'warehouse-zones';

    public static function getNavigationGroup(): string
    {
        return PanelNavigationGroup::Association->getLabel();
    }

    public static function getNavigationParentItem(): string
    {
        return 'Almacén';
    }

    protected static function foundTitle(): string
    {
        return 'Zzq zona del almacén';
    }
}
