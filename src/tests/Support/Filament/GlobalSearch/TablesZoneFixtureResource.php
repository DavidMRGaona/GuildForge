<?php

declare(strict_types=1);

namespace Tests\Support\Filament\GlobalSearch;

use App\Filament\Support\PanelNavigationGroup;
use Tests\Support\Filament\Navigation\AdminOnlyFixturePage;

/**
 * Hangs from a page that only the administration may open
 */
final class TablesZoneFixtureResource extends SameNameFixtureResource
{
    protected static ?string $slug = 'tables-zones';

    public static function getNavigationGroup(): string
    {
        return PanelNavigationGroup::Activities->getLabel();
    }

    public static function getNavigationParentItem(): string
    {
        return AdminOnlyFixturePage::getNavigationLabel();
    }

    protected static function foundTitle(): string
    {
        return 'Zzq zona de las mesas';
    }
}
