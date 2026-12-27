<?php

declare(strict_types=1);

namespace Tests\Support\Filament\Navigation;

use App\Filament\Support\PanelNavigationGroup;
use Filament\Pages\Page;

/**
 * Hangs from AdminOnlyFixturePage, and always says so, as module pages do
 */
final class ChildEntryFixturePage extends Page
{
    public static function getNavigationGroup(): string
    {
        return PanelNavigationGroup::Activities->getLabel();
    }

    public static function getNavigationParentItem(): string
    {
        return AdminOnlyFixturePage::getNavigationLabel();
    }

    public static function getNavigationLabel(): string
    {
        return 'Campañas de prueba';
    }

    public static function getNavigationUrl(): string
    {
        return '/admin/fixture-campaigns';
    }
}
