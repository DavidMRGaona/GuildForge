<?php

declare(strict_types=1);

namespace Tests\Support\Filament\Navigation;

use App\Filament\Support\PanelNavigationGroup;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Pages\Page;

/**
 * A module's main entry, open only to the administration
 */
final class AdminOnlyFixturePage extends Page
{
    public static function getNavigationGroup(): string
    {
        return PanelNavigationGroup::Activities->getLabel();
    }

    public static function getNavigationLabel(): string
    {
        return 'Mesas de prueba';
    }

    public static function getNavigationUrl(): string
    {
        return '/admin/fixture-tables';
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof UserModel && $user->isAdmin();
    }
}
