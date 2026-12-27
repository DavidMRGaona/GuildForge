<?php

declare(strict_types=1);

namespace Tests\Support\Filament\GlobalSearch;

use App\Filament\Support\PanelNavigationGroup;

/**
 * Hangs from no entry, names its group with the enum case and writes its label with a capital letter
 */
final class SiteZoneFixtureResource extends SameNameFixtureResource
{
    protected static ?string $slug = 'site-zones';

    public static function getPluralModelLabel(): string
    {
        return 'Zonas de prueba';
    }

    public static function getNavigationGroup(): PanelNavigationGroup
    {
        return PanelNavigationGroup::Site;
    }

    protected static function foundTitle(): string
    {
        return 'Zzq zona de la web';
    }
}
