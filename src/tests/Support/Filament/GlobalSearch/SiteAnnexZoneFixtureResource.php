<?php

declare(strict_types=1);

namespace Tests\Support\Filament\GlobalSearch;

use App\Filament\Support\PanelNavigationGroup;

/**
 * Nothing in the menu tells it apart from SiteZoneFixtureResource
 */
final class SiteAnnexZoneFixtureResource extends SameNameFixtureResource
{
    protected static ?string $slug = 'site-annex-zones';

    public static function getNavigationGroup(): string
    {
        return PanelNavigationGroup::Site->getLabel();
    }

    protected static function foundTitle(): string
    {
        return 'Zzq zona aneja de la web';
    }
}
