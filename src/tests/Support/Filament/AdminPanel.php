<?php

declare(strict_types=1);

namespace Tests\Support\Filament;

use Filament\Facades\Filament;
use Filament\Panel;
use LogicException;

/**
 * The admin panel for tests. Filament::getPanel() may answer null since Filament 5.11; a test
 * that needs the panel fails at once with a clear message instead of a call on null.
 */
final class AdminPanel
{
    public static function get(): Panel
    {
        return Filament::getPanel('admin') ?? throw new LogicException('The admin panel is not registered.');
    }
}
