<?php

declare(strict_types=1);

namespace Tests\Support\Filament\GlobalSearch;

use App\Filament\Support\PanelNavigationGroup;

/**
 * Closed to everybody: neither found nor hinted at by the headings of the others
 */
final class ForbiddenZoneFixtureResource extends SameNameFixtureResource
{
    protected static ?string $slug = 'forbidden-zones';

    public static function getNavigationGroup(): string
    {
        return PanelNavigationGroup::Association->getLabel();
    }

    public static function getNavigationParentItem(): string
    {
        return 'Reservado';
    }

    public static function canAccess(): bool
    {
        return false;
    }

    protected static function foundTitle(): string
    {
        return 'Zzq zona reservada';
    }
}
