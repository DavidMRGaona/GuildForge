<?php

declare(strict_types=1);

namespace Tests\Support\Filament\Navigation;

use App\Filament\Support\PanelNavigationGroup;
use Filament\Pages\Page;

/**
 * Named as AdminOnlyFixturePage, in another group and open to everybody
 */
final class OtherGroupFixturePage extends Page
{
    public static function getNavigationGroup(): string
    {
        return PanelNavigationGroup::Content->getLabel();
    }

    public static function getNavigationLabel(): string
    {
        return AdminOnlyFixturePage::getNavigationLabel();
    }
}
